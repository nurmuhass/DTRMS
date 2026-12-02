<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Models\UserAccount;
use Dtrms\Models\EmployeePositions;
use Dtrms\Models\Notifications;
use Dtrms\Services\EmployeeLeaveCalendar;
use Dtrms\Services\LocalDemoData;
use Dtrms\Models\WeeklySchedules;
use Dtrms\Services\PasswordPolicy;
use Dtrms\Services\WeeklyCompliance;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$config = require dirname(__DIR__) . '/bootstrap/app.php';
$connection = $config['database'];
if (!LocalDemoData::allowed($config)) {
    fwrite(STDERR, "Use APP_ENV=development and a dedicated loopback dtrms_test_demo_* schema.\n");
    exit(2);
}
$db = Database::connect($connection);
if ($db->query('SELECT DATABASE()')->fetchColumn()!==$connection['name']
    || (int)$db->query('SELECT @@port')->fetchColumn()!==(int)$connection['port']) {
    throw new RuntimeException('The connected demo database differs from the configured target.');
}
$now = new DateTimeImmutable();
$week = WeeklyCompliance::week($now);
$first = $week->modify('-5 weeks');
$next = $week->modify('+7 days');
if ((new WeeklySchedules($db))->start() === '') {
    fwrite(STDERR, "Apply the DTRMS migrations before loading demo data.\n");
    exit(2);
}
$roles = $db->query('SELECT code, id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$password = rtrim((string)fgets(STDIN),"\r\n");
if (strlen($password)<16) {
    fwrite(STDERR, "Supply a development-only password of at least 16 characters on stdin.\n");
    exit(2);
}
$hash = PasswordPolicy::hash($password);
unset($password);
LocalDemoData::lock($db);
$counts = Database::transaction($db, static function () use ($db, $now, $week, $first, $next, $roles, $hash): ?array {
    if ($db->query("SELECT id FROM departments WHERE code='DEMO-OPS'")->fetchColumn()) {
        return null;
    }
    LocalDemoData::assertEmpty($db);
    $cutover = $first->format('Y-m-d');
    $db->prepare("UPDATE system_settings SET setting_value=? WHERE setting_key='flexible_schedule_start'")->execute([$cutover]);
    $db->exec("UPDATE system_settings SET setting_value=JSON_SET(setting_value,'$.email_enabled',FALSE)
        WHERE setting_key='operational_configuration'");
    $department = $db->prepare('INSERT INTO departments(code,name) VALUES(?,?)');
    $user = $db->prepare('INSERT INTO users(role_id,department_id,staff_id,name,email,password_hash,created_at,must_change_password)
        VALUES(?,?,?,?,?,?,?,FALSE)');
    $created = WeeklyCompliance::utc($first->modify('-1 week'));
    $createUser = static function (string $role, ?int $dept, string $code, string $name) use ($db, $user, $roles, $hash, $created): int {
        $user->execute([$roles[$role], $dept, $code, $name, strtolower($code) . '@example.test', $hash, $created]);
        return (int) $db->lastInsertId();
    };
    $reviewer = $createUser('hr_manager', null, 'DEMO-HR', 'Demo HR Reviewer');
    $hrOfficer = $createUser('hr_officer',null,'DEMO-HR-O1','Adaeze Nwosu');
    $createUser('hr_officer',null,'DEMO-HR-O2','Hauwa Ibrahim');
    $control = $createUser('internal_control',null,'DEMO-IC-1','Chidi Okafor');
    $createUser('internal_control',null,'DEMO-IC-2','Mariam Bello');
    $createUser('system_admin',null,'DEMO-ADMIN','Amina Danjuma');
    $backups = [$createUser('supervisor',null,'DEMO-BACKUP-1','Emeka Nnamdi'),
        $createUser('supervisor',null,'DEMO-BACKUP-2','Ngozi Eze')];
    $catalogue = (new EmployeePositions($db))->positions($now->format('Y-m-d'));
    if (count($catalogue)<11) {
        throw new RuntimeException('The PHML position catalogue has not been migrated.');
    }
    $duty = $db->prepare('INSERT INTO department_supervisors(department_id,supervisor_id,assignment_role,started_at,assigned_by)
        VALUES(?,?,?,?,?)');
    $setHod = $db->prepare('UPDATE departments SET hod_id=? WHERE id=?');
    $positionAssignment = $db->prepare('INSERT INTO employee_position_assignments(user_id,effective_from,position_id,changed_by,reason)
        VALUES(?,?,?,?,?)');
    $verification = $db->prepare('INSERT INTO employee_classification_verifications
        (user_id,effective_from,grade,position_id,position_version_from,position_assigned_from,annual_days,allowance_amount,verified_by,reason)
        VALUES(?,?,?,?,?,?,?,?,?,?)');
    $assignment = $db->prepare('INSERT INTO supervisor_assignments(staff_id,supervisor_id,assigned_by,started_at) VALUES(?,?,?,?)');
    $legacy = $db->prepare('INSERT INTO staff_work_schedules(user_id,assignment_key,day_of_week,effective_from,created_by) VALUES(?,?,?,?,?)');
    $schedule = $db->prepare('INSERT INTO staff_weekly_schedules(user_id,week_start,week_end,status,submitted_at) VALUES(?,?,?,?,?)');
    $selected = $db->prepare('INSERT INTO staff_weekly_schedule_days(weekly_schedule_id,scheduled_date) VALUES(?,?)');
    $leave = $db->prepare("INSERT INTO staff_leaves(user_id,leave_type,start_date,end_date,reason,status,approved_by,approved_at,created_by)
        VALUES(?,'annual',?,?,'Demo planned absence',?,?,?,?)");
    $report = $db->prepare("INSERT INTO daily_reports(staff_id,department_id,report_date,content,achievement,challenges,status,
        reference_number,reporter_name,reporter_staff_code,department_name_snapshot,arrival_time,work_start_time,work_end_time,
        declared,working_minutes,first_submitted_at,submitted_at)
        VALUES(?,?,?,'Prepared the daily work register and reviewed open requests.','Closed assigned follow-up items.','No issues raised.',?,?,?,?,?,?,
        '08:30','16:30',1,480,?,?)");
    $revision = $db->prepare("INSERT INTO report_revisions(report_id,revision_number,revised_by,content,snapshot,submitted_at,working_minutes)
        SELECT id,1,staff_id,content,JSON_OBJECT('content',content,'achievement',achievement,'challenges',challenges,
        'arrival_time',arrival_time,'work_start_time',work_start_time,'work_end_time',work_end_time,'working_minutes',working_minutes),submitted_at,working_minutes
        FROM daily_reports WHERE id=?");
    $decision = $db->prepare("INSERT INTO report_approvals(report_id,revision_number,reviewer_id,stage,decision,comments,created_at)
        VALUES(?,1,?,?,?,'Demo review decision.',?)");
    $transition = $db->prepare('UPDATE daily_reports SET status=? WHERE id=?');
    $reportDetails = $db->prepare('UPDATE daily_reports SET work_ended_at=?,submission_timing=?,additional_information=? WHERE id=?');
    $reportNote = $db->prepare("UPDATE report_approvals SET note_to_hr='Synthetic note for HR review' WHERE report_id=? AND stage='supervisor'");
    $absenceInsert = $db->prepare("INSERT INTO staff_absence_requests(staff_id,department_id,scheduled_date,submitted_by,reason,status,decided_by,decided_at)
        VALUES(?,?,?,?,'Synthetic schedule exemption','approved',?,?)");
    $counts = ['departments' => 0, 'supervisors' => 0, 'staff' => 0, 'reports' => 0, 'leave' => 0, 'weekly_schedules' => 0];
    $leaveFixtures = [];
    foreach (['OPS' => 'Operations', 'FIN' => 'Finance', 'ICT' => 'ICT', 'ADM' => 'Administration', 'QAS'=>'Quality Assurance','LOG'=>'Logistics'] as $code => $label) {
        $deptName = "Demo $label";
        $department->execute(["DEMO-$code", $deptName]);
        $dept = (int) $db->lastInsertId();
        $counts['departments']++;
        $supervisor = $createUser('supervisor', $dept, "DEMO-$code-S", "$deptName Supervisor");
        $counts['supervisors']++;
        $duty->execute([$dept,$supervisor,'primary',$created,$reviewer]);
        $duty->execute([$dept,$backups[$counts['departments']%2],'backup',$created,$reviewer]);
        for ($index = 1; $index <= 7; $index++) {
            $staffCode = "DEMO-$code-$index";
            $given = ['Amara','Ibrahim','Zainab','Tunde','Ngozi','David','Khadija'];
            $families = ['Adebayo','Okeke','Bello','Danladi','Ibeh','Ekanem'];
            $name = $given[$index-1] . ' ' . $families[$counts['departments']-1];
            $staff = $createUser('staff', $dept, $staffCode, $name);
            $counts['staff']++;
            if ($index===1) {
                $setHod->execute([$staff,$dept]);
                $hod = $staff;
            }
            if ($index!==7) {
                $terms = $catalogue[($counts['staff']-1)%count($catalogue)];
                $date = max(substr($created,0,10),$terms['effective_from']);
                $positionAssignment->execute([$staff,$date,$terms['position_id'],$reviewer,'Synthetic PHML appointment']);
                $verification->execute([$staff,$date,$terms['grade'],$terms['position_id'],$terms['effective_from'],$date,
                    $terms['annual_days'],$terms['allowance_amount'],$reviewer,'Synthetic PHML appointment']);
            }
            if ($index>=2 && $index<=5) {
                $leaveFixtures[] = [$staff,$dept,$name,$supervisor,$hod];
            }
            if ($index===2 && $counts['departments']===1) {
                $newTerms = $catalogue[($counts['staff']+1)%count($catalogue)];
                $today = $now->format('Y-m-d');
                $positionAssignment->execute([$staff,$today,$newTerms['position_id'],$reviewer,'Synthetic promotion']);
                $verification->execute([$staff,$today,$newTerms['grade'],$newTerms['position_id'],$newTerms['effective_from'],$today,
                    $newTerms['annual_days'],$newTerms['allowance_amount'],$reviewer,'Synthetic promotion']);
            }
            $assignment->execute([$staff, $supervisor, $reviewer, $created]);
            $offsets = [[0, 2, 4], [1, 3, 5], [0, 1, 3]][$index % 3];
            $key = bin2hex(random_bytes(16));
            foreach ($offsets as $offset) {
                $legacy->execute([$staff, $key, $offset + 1, $first->format('Y-m-d'), $reviewer]);
            }

            $absenceStatus = [2 => 'approved', 4 => 'pending', 6 => 'rejected'][$index] ?? null;
            $absence = $week->modify("+{$offsets[0]} days")->format('Y-m-d');
            if ($index===3) {
                $absenceInsert->execute([$staff,$dept,$absence,$supervisor,$reviewer,WeeklyCompliance::utc($now)]);
            }
            if ($absenceStatus !== null) {
                $approved = $absenceStatus === 'approved';
                $leave->execute([$staff, $absence, $absence, $absenceStatus, $approved ? $reviewer : null,
                    $approved ? WeeklyCompliance::utc($now) : null, $reviewer]);
                $counts['leave']++;
            }

            for ($start = $first; $start <= $next; $start = $start->modify('+7 days')) {
                $startDate = $start->format('Y-m-d');
                if ($startDate >= $cutover) {
                    if ($start >= $week && $index === 7) {
                        continue;
                    }
                    $schedule->execute([$staff, $startDate, $start->modify('+6 days')->format('Y-m-d'),
                        $start <= $week ? 'locked' : 'submitted', WeeklyCompliance::utc(min($now,$start->modify('-1 day')->setTime(12,0)))]);
                    $scheduleId = (int) $db->lastInsertId();
                    foreach ($offsets as $offset) {
                        $selected->execute([$scheduleId, $start->modify("+$offset days")->format('Y-m-d')]);
                    }
                    $counts['weekly_schedules']++;
                }
                foreach ($offsets as $offset) {
                    $day = $start->modify("+$offset days");
                    $date = $day->format('Y-m-d');
                    $variation = ($index + (int) $day->format('z')) % 10;
                    if ($date >= $now->format('Y-m-d') || $variation === 0 || (($absenceStatus === 'approved' || $index===3) && $date === $absence)) {
                        continue;
                    }
                    $draft = $variation === 1;
                    $timing = $variation===2 ? 'early' : ($variation===3 ? 'backdated' : 'normal');
                    $submitted = match ($timing) {
                        'early'=>$day->setTime(16,45),
                        'backdated'=>min($now,$day->modify('+1 day')->setTime(9,0)),
                        default=>$day->setTime(17,0),
                    };
                    $stamp = WeeklyCompliance::utc($submitted);
                    $counts['reports']++;
                    $ref = 'DEMO-R-' . $counts['reports'];
                    $report->execute([$staff, $dept, $date, $draft ? 'draft' : 'submitted', $ref, $name, $staffCode,
                        $deptName, $variation % 3 === 0 ? '08:20' : '07:55', $draft ? null : $stamp, $draft ? null : $stamp]);
                    $reportId = (int) $db->lastInsertId();
                    if ($draft) {
                        continue;
                    }
                    $reportDetails->execute([WeeklyCompliance::utc($day->setTime(16,30)),$timing,
                        $variation%2 ? 'Synthetic follow-up for the next duty day.' : null,$reportId]);
                    $revision->execute([$reportId]);
                    if ($variation <= 3) {
                        continue;
                    }
                    $returned = $variation === 4;
                    $decision->execute([$reportId, $supervisor, 'supervisor', $returned ? 'returned' : 'approved', $stamp]);
                    if (!$returned && $variation===8) {
                        $reportNote->execute([$reportId]);
                    }
                    $transition->execute([$returned ? 'returned_by_supervisor' : 'pending_hr', $reportId]);
                    if ($variation >= 7) {
                        $returned = $variation === 7;
                        $decision->execute([$reportId, $reviewer, 'hr', $returned ? 'returned' : 'approved', $stamp]);
                        $transition->execute([$returned ? 'returned_by_hr' : 'hr_approved', $reportId]);
                    }
                }
            }
        }
    }
    $calendar = new EmployeeLeaveCalendar($db);
    $notifications = new Notifications($db);
    $positionModel = new EmployeePositions($db);
    $policy = $db->prepare('INSERT INTO employee_leave_requests
        (user_id,department_id,employee_name,employee_position,supervisor_id,hod_id,stages,stage,return_stage,version,type_code,
         start_date,end_date,working_days,consumes_balance,allowance,location,contact,reason,position_snapshot,allowance_amount,allowance_year,
         approved_leave_id,payment_status,created_at,type_label)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $history = $db->prepare('INSERT INTO employee_leave_history
        (request_id,revision,request_version,actor_id,actor_role,stage,action,comments,acted_at) VALUES (?,1,?,?,?,?,?,?,?)');
    $daysInsert = $db->prepare('INSERT INTO employee_leave_year_days(request_id,leave_year,workdays) VALUES (?,?,?)');
    $ledger = $db->prepare('INSERT INTO employee_leave_year_transactions
        (history_id,user_id,leave_year,leave_type,reserved_delta,approved_delta) VALUES (?,?,?,?,?,?)');
    $approved = $db->prepare("INSERT INTO staff_leaves
        (user_id,leave_type,start_date,end_date,reason,status,approved_by,approved_at,created_by)
        VALUES (?,?,?,?,?,'approved',?,?,?)");
    $allowance = $db->prepare("INSERT INTO employee_annual_allowances
        (user_id,leave_year,request_id,amount,position_terms,status) VALUES (?,?,?,?,?,'outstanding')");
    $scenarios = [
        ['annual','supervisor'],['annual','hod'],['annual','hr'],['annual','control'],
        ['annual','final'],['annual','processed'],['annual','returned'],['annual','rejected'],
        ['casual','supervisor'],['casual','processed'],['sick','hr'],['maternity','hod'],['official_assignment','processed'],
        ['annual','processed'],['annual','supervisor'],['annual','processed'],
    ];
    foreach ($scenarios as $index=>[$type,$stage]) {
        [$employee,$dept,$name,$supervisor,$hod] = $leaveFixtures[$index===15?13:$index];
        $start = $index===5 ? $week->modify('monday next week') : $week->modify('monday next week')->modify("+$index days");
        if ((int)$start->format('N')>5) {
            $start = $start->modify('next monday');
        }
        $end = $type==='maternity' ? EmployeeLeaveCalendar::monthLimit($start->format('Y-m-d'),2)
            : $start->modify('+1 day')->format('Y-m-d');
        if ($index===13) {
            $start = $week->modify('-2 weeks')->modify('+2 days');
            $end = $start->format('Y-m-d');
        } elseif ($index===15) {
            $start = $week->modify('monday next week');
            $end = $start->format('Y-m-d');
        } elseif ($index===14) {
            $year = (int)$now->format('Y');
            $start = new DateTimeImmutable("$year-12-27");
            $end = ($year+1) . '-01-05';
        }
        $start = $start->format('Y-m-d');
        $working = $calendar->days($start,$end,$dept);
        $routes = ['supervisor'=>[$supervisor,'supervisor'],'hod'=>[$hod,'staff'],'hr'=>[$hrOfficer,'hr_officer']];
        if ($type==='annual') {
            $routes['control'] = [$control,'internal_control'];
            $routes['final'] = [$reviewer,'hr_manager'];
        }
        $terms = $positionModel->verification($employee,$start);
        $isAnnual = $type==='annual';
        $consumes = $isAnnual || $type==='casual';
        $snapshot = $terms===null ? null : json_encode(['verification_id'=>$terms['id'],'position_id'=>$terms['position_id'],
            'name'=>$terms['name'],'grade'=>$terms['grade'],'annual_days'=>$terms['annual_days'],
            'allowance_amount'=>$terms['allowance_amount'],'effective_from'=>$terms['effective_from'],
            'position_version_from'=>$terms['position_version_from'],'position_assigned_from'=>$terms['position_assigned_from']],JSON_THROW_ON_ERROR);
        $leaveId = null;
        $timestamp = WeeklyCompliance::utc($now);
        if ($stage==='processed') {
            $approved->execute([$employee,$type==='maternity'?'parental':$type,$start,$end,'Synthetic processed leave',$reviewer,$timestamp,$employee]);
            $leaveId = (int)$db->lastInsertId();
        }
        $decisions = [];
        foreach ($routes as $label=>[$reviewerId,$reviewerRole]) {
            if ($label===$stage) {
                break;
            }
            $action = in_array($stage,['returned','rejected'],true) ? ($stage==='returned'?'return':'reject') : 'approve';
            $decisions[] = [$reviewerId,$reviewerRole,$label,$action];
            if ($action!=='approve') {
                break;
            }
        }
        $policy->execute([$employee,$dept,$name,$terms['name'] ?? null,$supervisor,$hod,json_encode(array_keys($routes),JSON_THROW_ON_ERROR),
            $stage,$stage==='returned'?'supervisor':null,1+count($decisions),$type,$start,$end,array_sum($working),(int)$consumes,
            (int)$isAnnual,'Lagos','00000','Synthetic workflow example',$snapshot,$isAnnual?$terms['allowance_amount']:null,
            $isAnnual?(int)substr($start,0,4):null,$leaveId,$stage==='processed' && $isAnnual?'outstanding':null,$timestamp,
            $calendar->policy($type,$start)['label']]);
        $request = (int)$db->lastInsertId();
        $history->execute([$request,1,$employee,'staff','supervisor','submit','Synthetic application',$timestamp]);
        $submittedEvent = (int)$db->lastInsertId();
        $version = 1;
        foreach ($decisions as [$reviewerId,$reviewerRole,$label,$action]) {
            $history->execute([$request,++$version,$reviewerId,$reviewerRole,$label,$action,'Synthetic workflow decision',$timestamp]);
        }
        $lastEvent = (int)$db->lastInsertId();
        foreach ($working as $year=>$count) {
            $daysInsert->execute([$request,$year,$count]);
            if ($consumes) {
                $calendar->openYear($employee,$terms['grade'] ?? 'junior',$year);
                $ledger->execute([$submittedEvent,$employee,$year,$type,$count,0]);
                if (in_array($stage,['processed','rejected'],true)) {
                    $ledger->execute([$lastEvent,$employee,$year,$type,-$count,$stage==='processed'?$count:0]);
                }
            }
        }
        if ($stage==='processed' && $isAnnual && $index!==15) {
            $allowance->execute([$employee,(int)substr($start,0,4),$request,$terms['allowance_amount'],$snapshot]);
            if ($index===13) {
                $db->prepare("UPDATE employee_annual_allowances SET status='paid',payment_date=?,payment_reference='SYNTHETIC-DEMO',
                    remarks='Synthetic history only',recorded_by=? WHERE request_id=?")->execute([$now->format('Y-m-d'),$reviewer,$request]);
                $db->prepare("UPDATE employee_leave_requests SET payment_status='paid',payment_date=?,payment_reference='SYNTHETIC-DEMO',
                    payment_updated_by=?,version=version+1 WHERE id=?")->execute([$now->format('Y-m-d'),$reviewer,$request]);
                $history->execute([$request,++$version,$reviewer,'hr_manager','payment','paid','Synthetic history only',$timestamp]);
            }
        }
        $recipient = $routes[$stage][0] ?? $employee;
        (new UserAccount($db))->audit('local_demo_leave_created',$reviewer,$employee,'employee_leave',$request,
            ['stage'=>$stage,'type'=>$type]);
        $notifications->publish($recipient,'leave_update',null,"demo:$request",message:'Synthetic leave workflow example',employeeLeave:$request);
    }
    $counts['employee_leave_requests'] = count($scenarios);
    $counts['approved_absence_requests'] = (int)$db->query('SELECT COUNT(*) FROM staff_absence_requests')->fetchColumn();
    $counts['accounts'] = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $counts['supervisors'] += count($backups);
    $counts['verified_positions'] = (int)$db->query('SELECT COUNT(*) FROM employee_classification_verifications')->fetchColumn();
    (new UserAccount($db))->audit('local_demo_data_loaded', null, null, 'demo_data', null, $counts);
    LocalDemoData::register($db);
    return $counts;
});

echo $counts === null ? "Demo data is already present. No changes made.\n"
    : json_encode($counts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;




