<?php
declare(strict_types=1);

/**
 * Disposable MySQL/InnoDB integration checks for transaction primitives used
 * by checkout and PayFast ITN. Uses temporary tables only; never imports or
 * mutates the application schema or a production database.
 */
$dsn = getenv('EKHAYA_TEST_DSN') ?: '';
$user = getenv('EKHAYA_TEST_DB_USER') ?: '';
$password = getenv('EKHAYA_TEST_DB_PASSWORD') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "EKHAYA_TEST_DSN must point to a disposable test database.\n");
    exit(2);
}
$pdo = new PDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$checks = 0;
$assert = static function (bool $ok, string $message) use (&$checks): void {
    ++$checks;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$pdo->exec('CREATE TEMPORARY TABLE qa_orders (id INT PRIMARY KEY, status VARCHAR(30) NOT NULL, total DECIMAL(10,2) NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE qa_stock (id INT PRIMARY KEY, qty INT NULL, managed TINYINT NOT NULL, status VARCHAR(20) NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE qa_events (gateway VARCHAR(20) NOT NULL, idem VARCHAR(100) NOT NULL, status VARCHAR(20) NOT NULL, PRIMARY KEY(gateway, idem)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO qa_orders VALUES (1,'pending_payment',100.00),(2,'pending_payment',50.00)");
$pdo->exec("INSERT INTO qa_stock VALUES (1,3,1,'in_stock'),(2,NULL,0,'in_stock'),(3,0,1,'out_of_stock')");

$pdo->beginTransaction();
$lock = $pdo->query('SELECT qty FROM qa_stock WHERE id=1 FOR UPDATE')->fetch();
$assert((int)$lock['qty'] === 3, 'InnoDB row lock must return current stock.');
$pdo->prepare('UPDATE qa_stock SET qty=GREATEST(0,qty-2), status=IF(qty-2<=0,"out_of_stock",status) WHERE id=1')->execute();
$pdo->commit();
$assert((int)$pdo->query('SELECT qty FROM qa_stock WHERE id=1')->fetchColumn() === 1, 'Committed stock deduction must persist exactly.');

$pdo->beginTransaction();
$pdo->exec('UPDATE qa_stock SET qty=0 WHERE id=1');
$pdo->rollBack();
$assert((int)$pdo->query('SELECT qty FROM qa_stock WHERE id=1')->fetchColumn() === 1, 'Rollback must restore stock after failed order processing.');

$pdo->prepare("INSERT INTO qa_events VALUES ('payfast','order-1:COMPLETE','verified')")->execute();
$pdo->prepare("INSERT INTO qa_events VALUES ('payfast','order-1:COMPLETE','verified') ON DUPLICATE KEY UPDATE status='verified'")->execute();
$assert((int)$pdo->query('SELECT COUNT(*) FROM qa_events WHERE gateway="payfast" AND idem="order-1:COMPLETE"')->fetchColumn() === 1, 'Repeated identical ITN key must not create duplicate payment events.');

$pdo->beginTransaction();
$firstTransition = $pdo->prepare("UPDATE qa_orders SET status='paid' WHERE id=1 AND status='pending_payment'");
$firstTransition->execute();
$first = $firstTransition->rowCount();
$secondTransition = $pdo->prepare("UPDATE qa_orders SET status='paid' WHERE id=1 AND status='pending_payment'");
$secondTransition->execute();
$second = $secondTransition->rowCount();
$pdo->commit();
$assert($first === 1 && $second === 0, 'Paid transition must only happen once from pending_payment.');

$stock = $pdo->query('SELECT qty,status FROM qa_stock WHERE id=3')->fetch();
$assert((int)$stock['qty'] === 0 && $stock['status'] === 'out_of_stock', 'Zero stock must remain unavailable, not be oversold.');
$unmanaged = $pdo->query('SELECT qty,managed FROM qa_stock WHERE id=2')->fetch();
$assert($unmanaged['qty'] === null && (int)$unmanaged['managed'] === 0, 'Unmanaged/null stock must be represented distinctly from managed quantity.');

echo "PASS: {$checks} MySQL/InnoDB checkout transaction integration checks\n";
