<?php
// Mengatur Timezone
date_default_timezone_set('Asia/Jakarta');

include 'db.php';

$sku  = $_POST['sku'];
$mode = $_POST['mode'];
$time = date('Y-m-d H:i:s'); // Waktu transaksi (WIB)

/* ==========================================================
   MODE 1 : STANDARD TRANSACTION (ACID)
========================================================== */
if ($mode === 'standard') {

    // Log awal transaksi
    $conn->exec("
        INSERT INTO db_transaction_logs (command, status, timestamp)
        VALUES ('START TRANSACTION;', 'BEGIN', '$time')
    ");

    $conn->beginTransaction();

    try {

        // Ambil data produk
        $stmt = $conn->prepare("
            SELECT title, stock
            FROM products
            WHERE sku = :sku
        ");

        $stmt->execute([
            'sku' => $sku
        ]);

        $product = $stmt->fetch();

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('SELECT stock FROM products WHERE sku=$sku;',
            'RUNNING',
            '$time')
        ");

        // Cek stok
        if (!$product || $product['stock'] <= 0) {

            $name = $product ? $product['title'] : 'Unknown';

            throw new Exception("Stok {$name} habis! Gagal memenuhi aturan bisnis.");
        }

        // Kurangi stok
        $stmtUpdate = $conn->prepare("
            UPDATE products
            SET stock = stock - 1
            WHERE sku = :sku
        ");

        $stmtUpdate->execute([
            'sku' => $sku
        ]);

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('UPDATE products SET stock = stock - 1;',
            'RUNNING',
            '$time')
        ");

        // Simpan order
        $stmtOrder = $conn->prepare("
            INSERT INTO pokemon_orders
            (sku, quantity, order_date)
            VALUES
            (:sku, 1, :order_date)
        ");

        $stmtOrder->execute([
            'sku' => $sku,
            'order_date' => $time
        ]);

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('INSERT INTO pokemon_orders VALUES(...);',
            'RUNNING',
            '$time')
        ");

        // Commit
        $conn->commit();

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('COMMIT; Transaksi Berhasil diselesaikan.',
            'COMMIT',
            '$time')
        ");

    } catch (Exception $e) {

        $conn->rollBack();

        $errMessage = $e->getMessage();

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('ROLLBACK; Alasan: $errMessage',
            'ROLLBACK',
            '$time')
        ");
    }

    header("Location: index.php");
    exit();
}

/* ==========================================================
   MODE 2 : SAVEPOINT DEMO
========================================================== */
elseif ($mode === 'savepoint_demo') {

    $conn->exec("
        INSERT INTO db_transaction_logs (command, status, timestamp)
        VALUES ('START TRANSACTION;',
        'BEGIN',
        '$time')
    ");

    $conn->beginTransaction();

    try {

        // Kurangi stok
        $stmt = $conn->prepare("
            UPDATE products
            SET stock = stock - 1
            WHERE sku = :sku
        ");

        $stmt->execute([
            'sku' => $sku
        ]);

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('UPDATE stock (Langkah Utama);',
            'RUNNING',
            '$time')
        ");

        // SAVEPOINT
        $conn->exec("SAVEPOINT titik_aman_stok");

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('SAVEPOINT titik_aman_stok;',
            'SAVEPOINT',
            '$time')
        ");

        // Simulasi gagal insert
        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('Mencoba INSERT order... [Sengaja Digagalkan]',
            'FAILED',
            '$time')
        ");

        // Rollback ke savepoint
        $conn->exec("ROLLBACK TO SAVEPOINT titik_aman_stok");

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES (
                'ROLLBACK TO SAVEPOINT titik_aman_stok; (Stok tetap berkurang, baris order dibatalkan)',
                'PARTIAL_ROLLBACK',
                '$time'
            )
        ");

        // Commit
        $conn->commit();

        $conn->exec("
            INSERT INTO db_transaction_logs (command, status, timestamp)
            VALUES ('COMMIT; Selesai dengan parsial rollback.',
            'COMMIT',
            '$time')
        ");

    } catch (Exception $e) {

        $conn->rollBack();
    }

    header("Location: index.php");
    exit();
}
?>