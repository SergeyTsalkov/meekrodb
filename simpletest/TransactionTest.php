<?php
// saving one of these also saves $also, from a callback (so one transaction deeper)
class ChainedUser extends MeekroORM {
  static $_tablename = 'users';
  public $also = null;

  function _post_update($fields) {
    if ($this->also) $this->also->Save();
  }
}

class TransactionTest extends SimpleTest {
  function __construct() {
    $this->resetDatabase();
  }

  function age() {
    return DB::queryFirstField("SELECT age FROM users WHERE user_id=1");
  }

  function setAge($age) {
    DB::update('users', ['age' => $age], ['user_id' => 1]);
  }

  // (mysql) cause a real deadlock, which our connection loses. This starts a transaction and locks
  // user 1, then $fn must try to lock user 2. Returns the exception that $fn throws
  function deadlock(callable $fn) {
    DB::startTransaction();
    $this->setAge(200);

    // mysqli, because the other connection has to wait for its lock while we run $fn
    $other = new mysqli(DB::$host, DB::$user, DB::$password, DB::$dbName, (int) DB::$port, (string) DB::$socket);
    $other->query("START TRANSACTION");
    // the deadlock victim is the transaction that has changed the least, so change a lot
    $other->query("INSERT INTO companies (name) VALUES ('x')" . str_repeat(",('x')", 200));
    $other->query("UPDATE users SET age=1 WHERE user_id=2");
    $other->query("UPDATE users SET age=1 WHERE user_id=1", MYSQLI_ASYNC);

    $e = $this->assertThrows($fn, 'Deadlock');
    $other->reap_async_query();
    $other->query("ROLLBACK");
    $other->close();
    return $e;
  }

  // the server has ended our transaction, and we know it: the next one is real, not a savepoint
  function assertTransactionEnded() {
    $this->assert(DB::transactionDepth() === 0);

    $age = $this->age();
    $this->assert(DB::startTransaction() === 1);
    $this->assert(DB::lastQuery() === 'START TRANSACTION');
    $this->setAge($age + 1);
    $this->assert(DB::rollback() === 0);
    $this->assert($this->age() === $age);
  }

  // * without nested_transactions, startTransaction() and rollback() go between depth 0 and 1
  function test_1_rollback() {
    $this->setAge(600);
    $this->assert(DB::startTransaction() === 1);
    $this->setAge(700);
    $this->setAge(800);
    $this->assert(DB::rollback() === 0);
    $this->assert($this->age() === '600');
  }

  // * with nested_transactions, each level can be committed or rolled back on its own
  function test_2_nested() {
    DB::$nested_transactions = true;

    $this->assert(DB::startTransaction() === 1);
      $this->setAge(700);
      $this->assert(DB::startTransaction() === 2);
        $this->setAge(800);
        $this->assert(DB::startTransaction() === 3);
          $this->assert(DB::transactionDepth() === 3);
          $this->setAge(500);
        $this->assert(DB::commit() === 2);
        $this->assert($this->age() === '500');
      $this->assert(DB::rollback() === 1);
      $this->assert($this->age() === '700');
    $this->assert(DB::commit() === 0);
    $this->assert($this->age() === '700');

    $this->setAge(600);
    DB::startTransaction();
      $this->setAge(700);
      DB::startTransaction();
        $this->setAge(800);
      DB::rollback();
      $this->assert($this->age() === '700');
    DB::rollback();
    $this->assert($this->age() === '600');

    DB::$nested_transactions = false;
  }

  // * rollback(true) rolls back every level at once
  function test_3_rollback_all() {
    DB::$nested_transactions = true;

    $this->setAge(200);
    $this->assert(DB::startTransaction() === 1);
    $this->setAge(300);
    $this->assert(DB::startTransaction() === 2);
    $this->setAge(400);
    $this->assert(DB::rollback(true) === 0);
    $this->assert($this->age() === '200');

    DB::$nested_transactions = false;
  }

  // * DBTransaction commits with commit(), and rolls back if it goes away without one
  function test_4_dbtransaction() {
    $this->setAge(100);
    $Transaction = new DBTransaction();
    $this->setAge(200);
    $Transaction->commit();
    $this->assert($this->age() === '200');

    $Transaction = new DBTransaction();
    $this->setAge(300);
    unset($Transaction);
    $this->assert($this->age() === '200');
    $this->assert(DB::transactionDepth() === 0);
  }

  // * an ordinary error doesn't end the transaction: the inner level can be rolled back on its own
  function test_5_ordinary_error() {
    DB::$nested_transactions = true;

    DB::startTransaction();
      $this->setAge(210);
      DB::startTransaction();
        $this->setAge(220);
        $this->assertThrows(function() { DB::insert('users', ['user_id' => 1]); });
        $this->assert(DB::transactionDepth() === 2);
      $this->assert(DB::rollback() === 1);
      $this->assert($this->age() === '210');
    $this->assert(DB::commit() === 0);
    $this->assert($this->age() === '210');

    DB::$nested_transactions = false;
  }

  // * (mysql) a deadlock ends the whole transaction: rollback() at each level is harmless, so the
  //   deadlock exception gets through, and the next transaction is a real one
  // * the same goes for nested ORM saves, and for a deadlock while fetching the rows of a walk
  function test_6_deadlock() {
    if ($this->db_type != 'mysql' || !extension_loaded('mysqli')) return;
    DB::$nested_transactions = true;
    $this->setAge(100);

    $e = $this->deadlock(function() {
      try {
        DB::startTransaction();
        try {
          DB::startTransaction();
          try {
            DB::update('users', ['age' => 200], ['user_id' => 2]);
          } finally { DB::rollback(); }
        } finally { DB::rollback(); }
      } finally { DB::rollback(); }
    });
    $this->assert($e instanceof MeekroDBException && $e->getCode() === 1213);
    $this->assert($e->getPrevious() instanceof PDOException);
    $this->assert($this->age() === '100');
    $this->assertTransactionEnded();

    $e = $this->deadlock(function() {
      $User = ChainedUser::Load(1);
      $User->age = 300;
      $User->also = ChainedUser::Load(2);
      $User->also->age = 200;
      $User->Save();
    });
    $this->assert($e instanceof MeekroDBException && $e->getCode() === 1213);
    $this->assert($e->getPrevious() instanceof PDOException);
    $this->assert($this->age() === '100');
    $this->assertTransactionEnded();

    $this->deadlock(function() {
      DB::startTransaction();
      $Walk = DB::queryWalk("SELECT * FROM users WHERE user_id<=2 ORDER BY user_id FOR UPDATE");
      while ($Walk->next());
    });
    $this->assertTransactionEnded();

    DB::$nested_transactions = false;
  }

  // * (mysql) a lock wait timeout only undoes the failed query, so the transaction stays open
  // * (mariadb) a write conflict under innodb_snapshot_isolation ends the transaction
  // * (mysql) so does losing the connection
  function test_7_other_mysql_errors() {
    if ($this->db_type != 'mysql') return;
    DB::$nested_transactions = true;
    $this->setAge(100);
    $other = new MeekroDB();

    DB::query("SET SESSION innodb_lock_wait_timeout=1");
    $other->startTransaction();
    $other->update('users', ['age' => 1], ['user_id' => 2]);
    DB::startTransaction();
      $this->setAge(200);
      DB::startTransaction();
        $e = $this->assertThrows(function() { DB::update('users', ['age' => 2], ['user_id' => 2]); });
        $this->assert($e->getCode() === 1205);
        $this->assert(DB::transactionDepth() === 2);
      $this->assert(DB::rollback() === 1);
      $this->assert($this->age() === '200');
    $this->assert(DB::rollback() === 0);
    $other->rollback();

    if (DB::query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")) {
      DB::query("SET SESSION innodb_snapshot_isolation=1");
      DB::startTransaction();
      DB::startTransaction();
      $this->age();
      $other->update('users', ['age' => 101], ['user_id' => 1]);
      $e = $this->assertThrows(function() { $this->setAge(200); });
      $this->assert($e->getCode() === 1020);
      $this->assertTransactionEnded();
    }

    DB::startTransaction();
    DB::startTransaction();
    $other->query("KILL %i", DB::queryFirstField("SELECT CONNECTION_ID()"));
    $e = $this->assertThrows(function() { $this->age(); });
    $this->assert(in_array($e->getCode(), [2006, 2013]));
    $this->assert(DB::transactionDepth() === 0);
    DB::disconnect(); // also undoes the SET SESSIONs

    DB::$nested_transactions = false;
  }
}
