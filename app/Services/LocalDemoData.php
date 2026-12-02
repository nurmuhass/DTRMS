<?php
declare(strict_types=1);

namespace Dtrms\Services;

use Dtrms\Core\Database;
use PDO;
use RuntimeException;

final class LocalDemoData
{
    private const MARKER = 'local_demo_seed_manifest';
    // Children precede their parents. Foreign keys remain enabled throughout.
    private const TABLES = [
        'notifications','notification_events','employee_leave_year_transactions','employee_leave_history',
        'employee_leave_year_days','employee_annual_allowances','employee_leave_requests','employee_leave_years',
        'staff_absence_requests','staff_leaves','report_approvals','report_revisions','daily_reports',
        'staff_weekly_schedule_days','staff_weekly_schedules','staff_work_schedules','department_supervisors',
        'supervisor_assignments','employee_classification_verifications','employee_position_assignments',
        'user_account_status_history','audit_logs','users','departments',
    ];

    public static function allowed(array $config): bool
    {
        return $config['environment']==='development' && $config['database']['host']==='127.0.0.1'
            && preg_match('/\Adtrms_test_demo_(?!backup_)[a-z0-9_]+\z/',$config['database']['name'])===1;
    }

    public static function lock(PDO $db): void
    {
        if ((int)$db->query("SELECT GET_LOCK(CONCAT('demo:',DATABASE()),10)")->fetchColumn()!==1) {
            throw new RuntimeException('Another demo operation is running.');
        }
    }

    public static function assertEmpty(PDO $db): void
    {
        foreach (self::TABLES as $table) {
            if ($db->query("SELECT 1 FROM `$table` LIMIT 1")->fetchColumn()) {
                throw new RuntimeException("Fresh demo seeding requires an empty $table table.");
            }
        }
    }

    public static function register(PDO $db): void
    {
        $rows = self::snapshot($db,self::TABLES);
        $db->prepare('INSERT INTO system_settings(setting_key,setting_value) VALUES (?,?)')
            ->execute([self::MARKER,json_encode($rows,JSON_THROW_ON_ERROR)]);
    }

    public static function inventory(PDO $db, bool $forUpdate = false): array
    {
        $query = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key=?' . ($forUpdate?' FOR UPDATE':''));
        $query->execute([self::MARKER]);
        $raw = $query->fetchColumn();
        if ($raw===false) {
            throw new RuntimeException('This schema has no managed demo seed manifest.');
        }
        $manifest = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (self::snapshot($db,self::TABLES)!==$manifest) {
            throw new RuntimeException('Current data differs from the seed manifest. Preserve the schema and create a new dedicated demo instead.');
        }
        return array_map(static fn (array $table): int => $table['count'],$manifest);
    }

    public static function reset(PDO $db, PDO $backup): array
    {
        self::lock($db);
        $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        return Database::transaction($db,static function () use ($db,$backup): array {
            $counts = self::inventory($db,true);
            $tables = self::baseTables($db);
            if ($tables!==self::baseTables($backup) || self::snapshot($db,$tables)!==self::snapshot($backup,$tables)) {
                throw new RuntimeException('The restored backup does not match the active schema data.');
            }
            $db->exec('UPDATE departments SET hod_id=NULL WHERE hod_id IS NOT NULL');
            foreach ($counts as $table=>$count) {
                if ($count && $db->exec("DELETE FROM `$table`")!==$count) {
                    throw new RuntimeException("Unexpected delete count for $table. The reset was rolled back.");
                }
            }
            $db->prepare('DELETE FROM system_settings WHERE setting_key=?')->execute([self::MARKER]);
            return $counts;
        });
    }

    private static function baseTables(PDO $db): array
    {
        return $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
            AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function snapshot(PDO $db,array $tables): array
    {
        $result = [];
        foreach ($tables as $table) {
            if (!preg_match('/\A[a-z0-9_]+\z/',$table)) {
                throw new RuntimeException('Unexpected schema table name.');
            }
            $rows = $db->query("SELECT * FROM `$table`");
            $digests = [];
            while (($row=$rows->fetch(PDO::FETCH_NUM))!==false) {
                $digests[] = hash('sha256',serialize($row));
            }
            sort($digests,SORT_STRING);
            $result[$table] = ['count'=>count($digests),'digest'=>hash('sha256',implode('',$digests))];
        }
        return $result;
    }
}
