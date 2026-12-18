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

  // * rollback(true) and rollbackAll() roll back every level at once, and commit(true) and
  //   commitAll() commit every level
  function test_3_all_levels() {
    DB::$nested_transactions = true;

    $this->setAge(200);
    $this->assert(DB::startTransaction() === 1);
    $this->setAge(300);
    $this->assert(DB::startTransaction() === 2);
    $this->setAge(400);
    $this->assert(DB::rollback(true) === 0);
    $this->assert($this->age() === '200');

    $ends = [
      // [end every level, the age afterwards]
      [function() { return DB::rollbackAll(); }, '200'],
      [function() { return DB::commit(true); }, '400'],
      [function() { return DB::commitAll(); }, '400'],
    ];
    foreach ($ends as list($end, $age)) {
      $this->setAge(200);
      DB::startTransaction();
      $this->setAge(300);
      DB::startTransaction();
      $this->setAge(400);
      $this->assert($end() === 0);
      $this->assert(DB::transactionDepth() === 0);
      $this->assert($this->age() === $age);
    }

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

  // run DB::transaction($fn), and return what it throws (assertThrows() doesn't catch Errors)
  function transactionThrows(callable $fn) {
    try {
      DB::transaction($fn);
    } catch (Throwable $e) {
      return $e;
    }
    $this->fail("expected transaction() to throw");
  }

  // * transaction() commits when the function returns, and returns its result, even a false or null
  // * it rolls back when the function throws, and rethrows the same exception or Error
  function test_8_transaction() {
    foreach (['result', false, null] as $i => $value) {
      $result = DB::transaction(function() use ($i, $value) {
        $this->assert(DB::transactionDepth() === 1);
        $this->setAge(100 + $i);
        return $value;
      });
      $this->assert($result === $value);
      $this->assert(DB::lastQuery() === 'COMMIT');
      $this->assert(DB::transactionDepth() === 0);
      $this->assert($this->age() === (string) (100 + $i));
    }

    foreach ([new Exception('oops'), new Error('oops')] as $thrown) {
      $e = $this->transactionThrows(function() use ($thrown) {
        $this->setAge(200);
        throw $thrown;
      });
      $this->assert($e === $thrown);
      $this->assert(DB::transactionDepth() === 0);
      $this->assert($this->age() === '102');
    }
  }

  // * nested, transaction() is a savepoint: it can fail without undoing the outer transaction,
  //   even if its function left another level open
  // * an outer failure undoes an inner transaction() that was committed
  function test_9_transaction_nested() {
    DB::$nested_transactions = true;
    $this->setAge(100);

    DB::transaction(function() {
      $this->setAge(110);
      $result = DB::transaction(function() {
        $this->assert(DB::transactionDepth() === 2);
        $this->setAge(120);
        return 'inner';
      });
      $this->assert($result === 'inner');
      $this->assert(DB::transactionDepth() === 1);
      $this->assert($this->age() === '120');

      $this->transactionThrows(function() {
        $this->setAge(130);
        DB::startTransaction();
        $this->setAge(140);
        throw new Exception('oops');
      });
      $this->assert(DB::transactionDepth() === 1);
      $this->assert($this->age() === '120');
    });
    $this->assert(DB::transactionDepth() === 0);
    $this->assert($this->age() === '120');

    $this->transactionThrows(function() {
      DB::transaction(function() { $this->setAge(130); });
      throw new Exception('oops');
    });
    $this->assert(DB::transactionDepth() === 0);
    $this->assert($this->age() === '120');

    DB::$nested_transactions = false;
  }

  // * if the rollback fails too, the original exception is still the one thrown
  // * if the commit fails, that level (and only that level) is rolled back
  function test_10_transaction_failures() {
    DB::$nested_transactions = true;
    $this->setAge(100);

    $thrown = new Exception('oops');
    $e = $this->transactionThrows(function() use ($thrown) {
      $e = $this->transactionThrows(function() use ($thrown) {
        DB::query("RELEASE SAVEPOINT LEVEL1"); // so there's nothing to roll back to
        throw $thrown;
      });
      $this->assert($e === $thrown);
      $this->assert($e->getPrevious() instanceof MeekroDBException); // from the rollback
      $this->assert(DB::transactionDepth() === 1);
      throw $e;
    });
    $this->assert($e === $thrown);
    $this->assert(DB::transactionDepth() === 0);

    $fail_commit = function(callable $fn) {
      $hook_id = DB::addHook('pre_run', function($hash) {
        if ($hash['func_name'] === 'commit') return 'NONSENSE';
      });
      $e = $this->transactionThrows($fn);
      DB::removeHook('pre_run', $hook_id);
      $this->assert($e instanceof MeekroDBException && $e->getQuery() === 'NONSENSE');
    };

    DB::transaction(function() use ($fail_commit) {
      $this->setAge(110);
      $fail_commit(function() { $this->setAge(120); });
      $this->assert(DB::transactionDepth() === 1);
      $this->assert($this->age() === '110');
    });
    $this->assert($this->age() === '110');

    $fail_commit(function() { $this->setAge(120); });
    $this->assert(DB::transactionDepth() === 0);
    $this->assert($this->age() === '110');
    $this->assert(DB::transaction(function() { return DB::transactionDepth(); }) === 1);

    DB::$nested_transactions = false;
  }

  // * if the function returns at a different depth than it started at, transaction() throws
  function test_11_transaction_depth_changed() {
    DB::$nested_transactions = true;
    $this->setAge(100);

    // a level left open: ours is rolled back, and the outer transaction carries on
    DB::transaction(function() {
      $this->setAge(110);
      $e = $this->transactionThrows(function() {
        DB::startTransaction();
        $this->setAge(120);
      });
      $this->assert($this->match_set($e->getMessage(), ['depth went from 2 to 3']));
      $this->assert(DB::transactionDepth() === 1);
    });
    $this->assert($this->age() === '110');

    // the transaction already ended
    $e = $this->transactionThrows(function() {
      $this->setAge(120);
      DB::transaction(function() { DB::rollback(true); throw new Exception('oops'); });
    });
    $this->assert($e->getMessage() === 'oops'); // an exception of its own is left alone
    $e = $this->transactionThrows(function() {
      $this->setAge(120);
      DB::rollback();
    });
    $this->assert($this->match_set($e->getMessage(), ['depth went from 1 to 0']));
    $this->assert(DB::transactionDepth() === 0);
    $this->assert($this->age() === '110');

    DB::$nested_transactions = false;
  }

  // * (mysql) a deadlock gets out through nested transaction()s, and leaves the depth at 0
  // * if the function catches the deadlock and returns, transaction() still throws
  function test_12_transaction_deadlock() {
    if ($this->db_type != 'mysql' || !extension_loaded('mysqli')) return;
    DB::$nested_transactions = true;

    $e = $this->deadlock(function() {
      DB::transaction(function() {
        DB::transaction(function() {
          DB::update('users', ['age' => 200], ['user_id' => 2]);
        });
      });
    });
    $this->assert($e instanceof MeekroDBException && $e->getCode() === 1213);
    $this->assert($e->getPrevious() instanceof PDOException);
    $this->assertTransactionEnded();

    $this->deadlock(function() {
      $deadlock = null;
      $e = $this->transactionThrows(function() use (&$deadlock) {
        try {
          DB::update('users', ['age' => 200], ['user_id' => 2]);
        } catch (MeekroDBException $e) {
          $deadlock = $e;
        }
      });
      $this->assert($this->match_set($e->getMessage(), ['depth went from 2 to 0']));
      throw $deadlock;
    });
    $this->assertTransactionEnded();

    DB::$nested_transactions = false;
  }

  // * if the commit of a nested ORM save fails, only the save is rolled back, not the outer transaction
  function test_13_orm_failed_commit() {
    DB::$nested_transactions = true;
    $this->setAge(100);

    DB::startTransaction();
    $this->setAge(110);
    $User = ChainedUser::Load(1);
    $User->age = 120;
    $hook_id = DB::addHook('pre_run', function($hash) {
      if ($hash['func_name'] === 'commit') return 'NONSENSE';
    });
    $this->assertThrows(function() use ($User) { $User->Save(); }, 'syntax');
    DB::removeHook('pre_run', $hook_id);
    $this->assert(DB::transactionDepth() === 1);
    $this->assert($this->age() === '110');
    DB::commit();
    $this->assert($this->age() === '110');

    DB::$nested_transactions = false;
  }

  // * without nested_transactions, transaction() refuses to run inside another transaction, and
  //   leaves that one alone; the same goes for an ORM save that uses a transaction
  function test_14_transaction_not_nested() {
    $this->setAge(100);
    $User = ChainedUser::Load(1);
    $User->_use_transactions = true;
    $User->age = 120;

    $inner = [
      function() { DB::transaction(function() { $this->setAge(120); }); },
      function() use ($User) { $User->Save(); },
    ];
    foreach ($inner as $fn) {
      DB::startTransaction();
      $this->setAge(110);
      $this->assertThrows($fn, 'unless nested_transactions is on');
      $this->assert(DB::transactionDepth() === 1);
      $this->assert($this->age() === '110');
      DB::rollback();
      $this->assert($this->age() === '100');
    }
  }

  // * (pgsql) a failed query aborts the transaction, so if the error was ignored, commit(), commitAll()
  //   and transaction() throw, instead of silently rolling back; the next transaction works
  // * rolling back the level that the query was in is enough to fix it
  function test_15_pgsql_aborted() {
    if ($this->db_type != 'pgsql') return;
    DB::$nested_transactions = true;
    $this->setAge(100);

    $ignore_error = function() {
      $this->setAge(110);
      $this->assertThrows(function() { DB::insert('users', ['user_id' => 1]); }, 'duplicate key');
      $this->assertThrows(function() { $this->age(); }, 'transaction is aborted');
    };
    $cases = [
      function() use ($ignore_error) { DB::startTransaction(); $ignore_error(); DB::commit(); },
      function() use ($ignore_error) { DB::startTransaction(); DB::startTransaction(); $ignore_error(); DB::commitAll(); },
      function() use ($ignore_error) { DB::transaction($ignore_error); },
    ];
    foreach ($cases as $fn) {
      $e = $this->assertThrows($fn, "Can't commit");
      $this->assert($this->match_set($e->getMessage(), ['duplicate key']));
      $this->assert(DB::transactionDepth() === 0);
      $this->assert($this->age() === '100');
    }

    DB::startTransaction();
    $this->setAge(110);
    DB::startTransaction();
    $ignore_error();
    DB::rollback();
    $this->assert(DB::commit() === 0);
    $this->assert($this->age() === '110');

    DB::$nested_transactions = false;
  }
}
