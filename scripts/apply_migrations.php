<?php
// Applies pending system DB migrations from the command line, using the same runner as the admin page.
// Usage: php apply_migrations.php <web root>. Exit 0 all applied, 1 a failure, 2 something needs the admin page.
if (PHP_SAPI !== 'cli') exit(1);
$web = rtrim($argv[1] ?? '/var/www', '/');
require $web . '/dashboard/includes/migration_runner.php';

$code = 0;
$applied = 0;
foreach (migration_registry() as $db => $meta) {
    try {
        $status = migration_status($db);
    } catch (Throwable $e) {
        echo "  [FAILED] $db: {$e->getMessage()}\n";
        $code = 1;
        continue;
    }
    if (empty($status['pending'])) continue;
    // A database with an empty ledger may already hold these tables: adopting a baseline is a manual choice
    if (empty($status['applied'])) {
        echo "  [TODO]   $db: nothing recorded yet, apply or adopt it on the admin Migrations page\n";
        $code = $code ?: 2;
        continue;
    }
    foreach ($status['pending'] as $m) {
        // Later migrations may depend on this one, so stop here for this database
        if ($m['destructive']) {
            echo "  [TODO]   $db: {$m['id']} is destructive, apply it on the admin Migrations page\n";
            $code = $code ?: 2;
            break;
        }
        try {
            migration_apply($db, $m['id'], false, 'deploy-script');
            echo "  [OK]     $db: applied {$m['id']}\n";
            $applied++;
        } catch (Throwable $e) {
            echo "  [FAILED] $db: {$e->getMessage()}\n";
            $code = 1;
            break;
        }
    }
}
if ($code === 0 && $applied === 0) echo "  [OK]     No pending migrations\n";
exit($code);
