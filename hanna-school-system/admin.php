<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
require __DIR__ . '/database.php';
require __DIR__ . '/site-content-defaults.php';
require __DIR__ . '/school-academics.php';
require __DIR__ . '/school-results.php';
require __DIR__ . '/school-attendance.php';
start_app_session();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        $error = 'Your session expired. Reload the page and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            $pdo = database();
            if ($action === 'login') {
                $username = strtolower(trim((string) ($_POST['username'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                $statement = $pdo->prepare(
                    'SELECT id, username, password_hash, full_name, role
                     FROM staff_users WHERE username = :username LIMIT 1'
                );
                $statement->execute(['username' => $username]);
                $user = $statement->fetch();
                if (!$user || !password_verify($password, $user['password_hash'])) {
                    $error = 'Sign-in failed. Check your username and password.';
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION['student']);
                    $_SESSION['staff'] = [
                        'id' => (int) $user['id'],
                        'name' => $user['full_name'],
                        'role' => $user['role'],
                    ];
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    redirect_to('admin.php');
                }
            } elseif ($action === 'logout') {
                unset($_SESSION['staff'], $_SESSION['student']);
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                redirect_to('admin.php');
            } elseif (isset($_SESSION['staff'])) {
                if ($action === 'application_status') {
                    if (!in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager', 'registrar'], true)) {
                        http_response_code(403);
                        $error = 'Your account cannot review admission applications.';
                    } else {
                    $status = (string) ($_POST['status'] ?? '');
                    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$id || !in_array($status, ['pending', 'approved', 'rejected'], true)) {
                        $error = 'Invalid application update.';
                    } else {
                        $pdo->beginTransaction();
                        $lookup = $pdo->prepare('SELECT * FROM admission_applications WHERE id = :id FOR UPDATE');
                        $lookup->execute(['id' => $id]);
                        $application = $lookup->fetch();
                        if (!$application) {
                            $pdo->rollBack();
                            $error = 'That application no longer exists.';
                        } else {
                            $statement = $pdo->prepare('UPDATE admission_applications SET status = :status WHERE id = :id');
                            $statement->execute(['status' => $status, 'id' => $id]);
                            $credentialMessage = '';
                            if ($status === 'approved') {
                                $accountLookup = $pdo->prepare(
                                    'SELECT student_id FROM student_accounts WHERE application_id = :application_id'
                                );
                                $accountLookup->execute(['application_id' => $id]);
                                $studentId = $accountLookup->fetchColumn();
                                if (!is_string($studentId)) {
                                    $studentId = 'HSS-' . strtoupper(bin2hex(random_bytes(8)));
                                    $temporaryPassword = bin2hex(random_bytes(8));
                                    $fullName = trim(implode(' ', [
                                        $application['first_name'],
                                        $application['father_name'],
                                        $application['grandfather_name'],
                                    ]));
                                    $createAccount = $pdo->prepare(
                                        "INSERT INTO student_accounts
                                            (application_id, student_id, full_name, password_hash)
                                         VALUES (:application_id, :student_id, :full_name, :password_hash)"
                                    );
                                    $createAccount->execute([
                                        'application_id' => $id,
                                        'student_id' => $studentId,
                                        'full_name' => $fullName,
                                        'password_hash' => password_hash($temporaryPassword, PASSWORD_DEFAULT),
                                    ]);
                                    $credentialMessage = ' Student sign-in: ' . $studentId
                                        . ' · temporary password: ' . $temporaryPassword
                                        . '. Share these privately; the student can change the password after sign-in.';
                                } else {
                                    $credentialMessage = ' The student account already exists as ' . $studentId
                                        . '; its password was not shown.';
                                }
                                $enableAccount = $pdo->prepare(
                                    "UPDATE student_accounts SET status = 'active' WHERE application_id = :application_id"
                                );
                                $enableAccount->execute(['application_id' => $id]);
                            } else {
                                $disableAccount = $pdo->prepare(
                                    "UPDATE student_accounts SET status = 'disabled' WHERE application_id = :application_id"
                                );
                                $disableAccount->execute(['application_id' => $id]);
                            }
                            $pdo->commit();
                            set_notice('Application status updated.' . $credentialMessage);
                            redirect_to('admin.php#applications');
                        }
                    }
                    }
                } elseif ($action === 'message_read') {
                    if (!in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager', 'registrar'], true)) {
                        http_response_code(403);
                        $error = 'Your account cannot manage contact messages.';
                    } else {
                        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                        if (!$id) {
                            $error = 'Invalid message update.';
                        } else {
                            $statement = $pdo->prepare('UPDATE contact_messages SET is_read = 1 WHERE id = :id');
                            $statement->execute(['id' => $id]);
                            set_notice('Message marked as read.');
                            redirect_to('admin.php#messages');
                        }
                    }
                }
            }
        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Hanna SRS admin error: ' . $exception->getMessage());
            $error = 'The request could not be completed. Check the database connection and try again.';
        }
    }
}

$staff = $_SESSION['staff'] ?? null;
$notice = take_notice();
$applications = [];
$messages = [];
$websiteContent = default_site_content();
$siteMedia = [];
$teachers = [];
$managedStaff = [];
$courseAssignments = [];
$resultReports = [];
$attendanceReports = [];
$timetableEntries = [];
$teacherHomework = [];
$homeworkOverview = [];
$attendanceFrom = (new DateTimeImmutable('today'))->modify('-29 days')->format('Y-m-d');
$attendanceTo = (new DateTimeImmutable('today'))->format('Y-m-d');
$stats = ['applications' => 0, 'pending' => 0, 'unread' => 0];
$oversightStats = ['active_students' => 0, 'teachers' => 0, 'pending_admissions' => 0, 'published_results' => 0, 'attendance_30_days' => 0];
$enrollmentByGrade = [];
if ($staff && in_array($staff['role'] ?? '', ['director', 'manager', 'registrar'], true)) {
    try {
        $pdo = database();
        $stats['applications'] = (int) $pdo->query('SELECT COUNT(*) FROM admission_applications')->fetchColumn();
        $stats['pending'] = (int) $pdo->query("SELECT COUNT(*) FROM admission_applications WHERE status = 'pending'")->fetchColumn();
        $stats['unread'] = (int) $pdo->query('SELECT COUNT(*) FROM contact_messages WHERE is_read = 0')->fetchColumn();
        $applications = $pdo->query('SELECT * FROM admission_applications ORDER BY created_at DESC LIMIT 300')->fetchAll();
        $messages = $pdo->query('SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT 300')->fetchAll();
        if (in_array($staff['role'] ?? '', ['director', 'manager'], true)) {
            $savedContent = $pdo->query('SELECT content_json FROM site_content WHERE id = 1')->fetchColumn();
            if (is_string($savedContent)) {
                $decodedContent = json_decode($savedContent, true);
                if (is_array($decodedContent)) {
                    $decodedContent = normalize_site_content($decodedContent);
                }
                if (is_array($decodedContent) && validate_site_content($decodedContent, $websiteContent) === null) {
                    $websiteContent = $decodedContent;
                }
            }
            $siteMedia = $pdo->query(
                'SELECT id, slot, filename, title, alt_text, size_bytes, created_at
                 FROM site_media ORDER BY created_at DESC, id DESC'
            )->fetchAll();
            $teachers = $pdo->query(
                "SELECT id, username, full_name, created_at FROM staff_users
                 WHERE role = 'teacher' ORDER BY full_name"
            )->fetchAll();
            $managedStaff = $pdo->query(
                'SELECT id, username, full_name, role, created_at FROM staff_users
                 ORDER BY role, full_name'
            )->fetchAll();
            $courseAssignments = $pdo->query(
                'SELECT a.id, a.grade, a.stream, a.course_name, t.full_name AS teacher_name, t.username
                 FROM teacher_course_assignments a
                 JOIN staff_users t ON t.id = a.teacher_id
                 ORDER BY a.grade, a.stream, a.course_name, t.full_name'
            )->fetchAll();
            $resultReports = submitted_result_reports($pdo);
            $attendanceReports = attendance_class_report($pdo, $attendanceFrom, $attendanceTo);
            $timetableEntries = $pdo->query(
                'SELECT timetable.id, timetable.grade, timetable.stream, timetable.weekday,
                        timetable.period, timetable.starts_at, timetable.ends_at, timetable.course_name,
                        timetable.room, timetable.teacher_id, teacher.full_name AS teacher_name
                 FROM class_timetable timetable
                 LEFT JOIN staff_users teacher ON teacher.id = timetable.teacher_id
                 ORDER BY timetable.grade, timetable.stream, timetable.weekday, timetable.starts_at'
            )->fetchAll();
            $homeworkOverview = $pdo->query(
                'SELECT homework.id, homework.grade, homework.stream, homework.course_name,
                        homework.title, homework.instructions, homework.due_date,
                        teacher.full_name AS teacher_name, COUNT(DISTINCT submission.id) AS submission_count
                 FROM homework_assignments homework
                 JOIN staff_users teacher ON teacher.id = homework.teacher_id
                 LEFT JOIN homework_submissions submission ON submission.homework_id = homework.id
                 GROUP BY homework.id
                 ORDER BY homework.due_date IS NULL, homework.due_date, homework.created_at DESC'
            )->fetchAll();
        }
    } catch (Throwable $exception) {
        error_log('Hanna SRS admin data load failed: ' . $exception->getMessage());
        $error = 'Could not load school records. Check the database connection.';
    }
}
if ($staff && in_array($staff['role'] ?? '', ['school_supervisor', 'education_office_chief'], true)) {
    try {
        $pdo = database();
        $oversightStats['active_students'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM student_accounts WHERE status = 'active'"
        )->fetchColumn();
        $oversightStats['teachers'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM staff_users WHERE role = 'teacher'"
        )->fetchColumn();
        $oversightStats['pending_admissions'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM admission_applications WHERE status = 'pending'"
        )->fetchColumn();
        $oversightStats['published_results'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM student_results WHERE status = 'published'"
        )->fetchColumn();
        $oversightStats['attendance_30_days'] = (int) $pdo->query(
            'SELECT COUNT(*) FROM student_attendance WHERE attendance_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)'
        )->fetchColumn();
        $enrollmentByGrade = $pdo->query(
            "SELECT application.grade, application.stream, COUNT(student.id) AS student_count
             FROM student_accounts student
             JOIN admission_applications application ON application.id = student.application_id
             WHERE student.status = 'active'
             GROUP BY application.grade, application.stream
             ORDER BY application.grade, application.stream"
        )->fetchAll();
    } catch (Throwable $exception) {
        error_log('Hanna SRS oversight summary load failed: ' . $exception->getMessage());
        $error = 'Could not load the school summary. Check the database connection.';
    }
}
if ($staff && ($staff['role'] ?? '') === 'teacher') {
    try {
        $pdo = database();
        $assignmentQuery = $pdo->prepare(
            'SELECT a.id, a.grade, a.stream, a.course_name, t.full_name AS teacher_name, t.username
             FROM teacher_course_assignments a
             JOIN staff_users t ON t.id = a.teacher_id
             WHERE a.teacher_id = :teacher_id
             ORDER BY a.grade, a.stream, a.course_name'
        );
        $assignmentQuery->execute(['teacher_id' => (int) $staff['id']]);
        $courseAssignments = $assignmentQuery->fetchAll();
        $homeworkQuery = $pdo->prepare(
            'SELECT id, grade, stream, course_name, title, instructions, due_date, created_at
             FROM homework_assignments WHERE teacher_id = :teacher_id
             ORDER BY due_date IS NULL, due_date, created_at DESC'
        );
        $homeworkQuery->execute(['teacher_id' => (int) $staff['id']]);
        $teacherHomework = $homeworkQuery->fetchAll();
    } catch (Throwable $exception) {
        error_log('Hanna SRS teacher assignments load failed: ' . $exception->getMessage());
        $error = 'Could not load your course assignments. Check the database connection.';
    }
}
$courseCatalog = school_course_catalog();
$ethiopianYear = (int) date('Y') - ((int) date('n') > 9 || ((int) date('n') === 9 && (int) date('j') >= 12) ? 7 : 8);
$defaultAcademicYear = $ethiopianYear . ' E.C.';
$staffRoleLabel = ucwords(str_replace('_', ' ', (string) ($staff['role'] ?? '')));
?><!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Staff Admin · Hanna Secondary School</title>
<style>
:root{font-family:Nunito,system-ui,sans-serif;color:#14213d;background:#f1f4fa}*{box-sizing:border-box}body{margin:0}.top{background:#102e70;color:white;padding:18px max(24px,calc((100% - 1200px)/2));display:flex;align-items:center;gap:14px;flex-wrap:wrap;border-bottom:4px solid #f8b911}.top strong{font-size:18px}.top .right{margin-left:auto;display:flex;align-items:center;gap:12px}.wrap{max-width:1200px;margin:28px auto;padding:0 20px}.card{background:white;border:1px solid #dbe3f2;border-radius:14px;padding:20px;margin-bottom:18px}.login{max-width:460px;margin:10vh auto}h1{margin:0 0 8px;font-size:25px}h2{font-size:20px;margin:0 0 14px}p.muted{color:#5b6785}label{display:block;font-size:13px;font-weight:800;margin:12px 0 5px}input,select,textarea{font:inherit;padding:9px 11px;border:1px solid #ccd6e8;border-radius:8px;background:#fff;color:inherit}textarea{width:100%;min-height:72px;resize:vertical}.login input{width:100%}button,.btn{font:700 13px system-ui;padding:8px 13px;border:1px solid #dbe3f2;border-radius:8px;color:#14213d;background:#fff;cursor:pointer;text-decoration:none;display:inline-block}button.primary,.btn.primary{background:#1e4fb0;color:white;border-color:#1e4fb0}button.danger{color:#922626;border-color:#e4baba}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}.stat b{font-size:27px;color:#1e4fb0;display:block}.stat span,small{color:#5b6785}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:860px}th,td{text-align:left;padding:10px;border-bottom:1px solid #e5eaf3;vertical-align:top}th{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#52617f;background:#f7f9fd}td{font-size:14px}.status{font-weight:800;text-transform:capitalize}.error,.notice{padding:10px 12px;border-radius:8px}.error{background:#fff0f0;color:#982222}.notice{background:#e8f7ed;color:#14633a}.actions{display:flex;gap:6px;align-items:center}.actions form{margin:0}.admin-nav{display:flex;gap:8px;flex-wrap:wrap;margin:18px 0}.admin-nav a{color:#1e4fb0;font-weight:800;text-decoration:none;background:#fff;padding:9px 14px;border:1px solid #dbe3f2;border-radius:9px}.cms-group{border:1px solid #dbe3f2;border-radius:12px;padding:16px;margin:14px 0}.cms-group legend{font-weight:900;color:#1e4fb0;padding:0 8px}.cms-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px}.cms-field label{margin:0 0 4px}.cms-item{border:1px solid #e5eaf3;background:#f8faff;border-radius:10px;padding:12px;margin:10px 0}.cms-item-head{display:flex;align-items:center;justify-content:space-between;font-weight:800}.cms-field textarea{min-height:64px}.media-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px}.media-card{border:1px solid #dbe3f2;border-radius:12px;padding:12px;background:#f8faff}.media-card img{width:100%;height:150px;object-fit:cover;border-radius:8px;background:#e6ebf4}.media-card input{width:100%}.slot{display:inline-block;background:#e8efff;color:#1e4fb0;border-radius:99px;padding:3px 9px;font-size:11px;font-weight:900;text-transform:uppercase}#cms-status{font-weight:800}.error[hidden],.notice[hidden]{display:none}.owner-help{border-left:5px solid #f8b911;background:#fff9e6;padding:14px 16px;border-radius:8px;margin:14px 0}.owner-help p{margin:5px 0}.owner-help a{font-weight:800;color:#1e4fb0}@media(max-width:600px){.top{padding:16px}.top .right{margin-left:0}.wrap{padding:0 12px;margin:14px auto}.card{padding:15px}}
</style><link rel="stylesheet" href="school-theme.css"><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;700&display=swap" rel="stylesheet"></head><body>
<header class="top"><strong>Hanna Secondary School</strong><span>Staff administration</span>
<?php if ($staff): ?><div class="right"><span><?= escape_html($staff['name']) ?> · <?= escape_html($staffRoleLabel) ?></span>
<form method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="action" value="logout"><button type="submit">Sign out</button></form></div><?php endif; ?></header>
<?php if (!$staff): ?>
<main class="card login"><h1>Website owner / staff sign in</h1><p class="muted">Sign in with your school staff account. Director and Manager accounts can edit website content and manage staff roles. After signing in, use “School images and gallery” to replace homepage slides, the school logo, or gallery photos.</p>
<div class="owner-help"><p><strong>የድረ-ገጹን መረጃ ለማስተካከል</strong> በDirector ወይም Manager መለያ ይግቡ። ከገቡ በኋላ “Website manager” ይምረጡ። የመነሻ ገጽ ምስሎችን፣ የትምህርት ቤቱን አርማ እና የፎቶ ማህደሩን ለመቀየር “School images and gallery” ይጠቀሙ።</p><p>If you have not created an administrator account yet, use <a href="setup.php">first-time setup</a>. Setup works only before the first staff account exists.</p></div>
<?php if ($error !== ''): ?><p class="error"><?= escape_html($error) ?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="action" value="login">
<label for="username">Username</label><input id="username" name="username" required autocomplete="username">
<label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password">
<p><button class="primary" type="submit">Sign in</button></p></form><a href="index.html">Back to school website</a></main>
<?php else: ?>
<main class="wrap">
<?php if ($notice): ?><p class="notice"><?= escape_html($notice) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?= escape_html($error) ?></p><?php endif; ?>
<section class="card" id="password-settings">
<h2>Change your password</h2>
<p class="muted">Use your current password to set a new one. Choose at least 12 characters and do not share it.</p>
<form id="password-change-form">
<div class="cms-fields">
<div><label for="current-password">Current password</label><input id="current-password" name="current_password" type="password" required autocomplete="current-password"></div>
<div><label for="new-password">New password</label><input id="new-password" name="new_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
<div><label for="confirm-password">Confirm new password</label><input id="confirm-password" name="confirm_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
</div><p><button class="primary" type="submit">Update password</button></p><p id="password-status" role="status" aria-live="polite"></p>
</form></section>
<?php if (in_array(($staff['role'] ?? ''), ['school_supervisor', 'education_office_chief'], true)): ?>
<section class="card" id="oversight-dashboard">
<h1><?= ($staff['role'] ?? '') === 'school_supervisor' ? 'School supervisor dashboard' : 'Education office summary' ?></h1>
<p class="muted">Read-only summary for this school installation. This view contains aggregate counts only; student names, IDs, contacts, and individual marks are not shown.</p>
<div class="stats">
<div class="card stat"><b><?= $oversightStats['active_students'] ?></b><span>Active students</span></div>
<div class="card stat"><b><?= $oversightStats['teachers'] ?></b><span>Teachers</span></div>
<div class="card stat"><b><?= $oversightStats['pending_admissions'] ?></b><span>Pending applications</span></div>
<div class="card stat"><b><?= $oversightStats['published_results'] ?></b><span>Published course results</span></div>
<div class="card stat"><b><?= $oversightStats['attendance_30_days'] ?></b><span>Attendance records · last 30 days</span></div>
</div>
<h2>Active enrollment by grade and stream</h2>
<div class="table-wrap"><table><thead><tr><th>Grade</th><th>Stream</th><th>Active students</th></tr></thead><tbody>
<?php foreach ($enrollmentByGrade as $enrollment): ?><tr><td><?= (int) $enrollment['grade'] ?></td><td><?= escape_html($enrollment['stream'] !== '' ? $enrollment['stream'] : 'General') ?></td><td><?= (int) $enrollment['student_count'] ?></td></tr><?php endforeach; ?>
<?php if (!$enrollmentByGrade): ?><tr><td colspan="3">No active enrollment records.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<?php endif; ?>
<?php if (in_array(($staff['role'] ?? ''), ['director', 'manager'], true)): ?>
<section class="card owner-help" aria-label="Website owner quick guide">
<h2>Website owner controls</h2>
<p>To change school text, open <a href="#website-manager">Website manager</a>, edit the fields, then press <strong>Save website changes</strong>. To upload or replace photos, use <a href="#media-manager">School images and gallery</a>. Preview your published changes with <a href="index.html" target="_blank" rel="noopener">View public website</a>; refresh that page if it was already open.</p>
<p><strong>የድረ-ገጹን መረጃ ለማስተካከል:</strong> “Website manager” ይክፈቱ፣ ጽሑፎቹን ያስተካክሉና “Save website changes” ይጫኑ። ምስል ለመጫን ወይም ለመተካት “School images and gallery” ይጠቀሙ። “View public website” በመጫን ለውጡን ይመልከቱ።</p>
</section>
<nav class="admin-nav" aria-label="Manager sections"><a href="#website-manager">Website manager</a><a href="#media-manager">School images and gallery</a><a href="#staff-accounts">Staff accounts</a><a href="#course-assignments">Course assignments</a><a href="#timetable-manager">Class timetable</a><a href="#homework-overview">Homework oversight</a><a href="#result-reports">Teacher reports</a><a href="#attendance-reports">Attendance reports</a><a href="#gradebook">Gradebook</a><a href="#applications">Admissions</a><a href="#messages">Contact messages</a><a href="index.html" target="_blank" rel="noopener">View public website ↗</a></nav>
<section class="stats">
<div class="card stat"><b><?= $stats['applications'] ?></b><span>Applications received</span></div>
<div class="card stat"><b><?= $stats['pending'] ?></b><span>Awaiting review</span></div>
<div class="card stat"><b><?= $stats['unread'] ?></b><span>Unread messages</span></div>
</section>
<section class="card" id="website-manager">
<h1>Website manager</h1>
<p class="muted">Update school information, every editable public-page text, announcements, staff and academic-calendar entries, including official school social-media links. Enter English in the first field and its Amharic translation in the paired field; visitors see the selected language. If an Amharic translation is blank, the English text is shown. Use information approved by the school.</p>
<div class="owner-help"><strong>Before publishing:</strong> confirm the official school name, address, phone, email, admission dates, subjects, fees and calendar with the school. Use real school-approved photos and provide a clear image description. Do not publish student personal information without permission.<p><strong>ይፋ ከማድረግዎ በፊት:</strong> የትምህርት ቤቱን ስም፣ አድራሻ፣ ስልክ፣ ኢሜይል፣ የምዝገባ ቀናትና የትምህርት መረጃ ከትምህርት ቤቱ ያረጋግጡ። የተፈቀዱ የትምህርት ቤቱን ምስሎች ብቻ ይጠቀሙ፤ የተማሪን የግል መረጃ ያለፈቃድ አታትሙ።</p></div>
<div id="cms-status" role="status" aria-live="polite"></div>
<form id="website-content-form"><div id="website-content-fields"></div><button class="primary" type="submit">Save website changes</button> <a class="btn" href="index.html" target="_blank" rel="noopener">Preview public website</a></form>
</section>
<section class="card" id="media-manager">
<h2>School images and gallery</h2>
<p class="muted">Replace the school logo and any of the eight homepage slideshow photos, or add and replace gallery photos. Choose the image location below; uploading to a logo or slide replaces its current image. For gallery photos, choose an existing photo to replace it or leave the selector on “Add as a new gallery photo.” JPEG, PNG and WebP files up to 5 MB are supported.</p>
<form id="image-upload-form">
<div class="cms-fields">
<div><label for="image-slot">Where should the image appear?</label><select id="image-slot" name="slot"><option value="hero">Shared homepage fallback</option><?php for ($slide = 1; $slide <= 8; $slide++): ?><option value="hero_<?= $slide ?>">Homepage slide <?= $slide ?></option><?php endfor; ?><option value="logo">School logo</option><option value="gallery">School gallery</option></select></div>
<div id="replace-image-wrap" hidden><label for="replace-image">Replace gallery photo (optional)</label><select id="replace-image" name="replace_id"><option value="">Add as a new gallery photo</option><?php foreach ($siteMedia as $media): if ($media['slot'] === 'gallery'): ?><option value="<?= (int) $media['id'] ?>"><?= escape_html($media['title']) ?></option><?php endif; endforeach; ?></select></div>
<div><label for="image-title">Image title / gallery caption</label><input id="image-title" name="title" maxlength="120" placeholder="e.g. Our school campus"></div>
<div><label for="image-alt">Accessible description</label><input id="image-alt" name="alt_text" maxlength="180" placeholder="Describe what is in the image"></div>
<div><label for="image-file">Choose image</label><input id="image-file" name="image" type="file" accept="image/jpeg,image/png,image/webp" required></div>
</div><p><button class="primary" type="submit">Upload image</button></p></form>
<div id="media-library" class="media-grid">
<?php foreach ($siteMedia as $media): ?><article class="media-card" data-media-id="<?= (int) $media['id'] ?>">
<img src="<?= escape_html('uploads/images/' . $media['filename']) ?>" alt="<?= escape_html($media['alt_text']) ?>">
<span class="slot"><?= escape_html(match ($media['slot']) {
    'hero' => 'Shared homepage fallback',
    'hero_1' => 'Homepage slide 1',
    'hero_2' => 'Homepage slide 2',
    'hero_3' => 'Homepage slide 3',
    'hero_4' => 'Homepage slide 4',
    'hero_5' => 'Homepage slide 5',
    'hero_6' => 'Homepage slide 6',
    'hero_7' => 'Homepage slide 7',
    'hero_8' => 'Homepage slide 8',
    default => ucfirst($media['slot']),
}) ?></span>
<label>Title</label><input class="media-title" maxlength="120" value="<?= escape_html($media['title']) ?>">
<label>Accessible description</label><input class="media-alt" maxlength="180" value="<?= escape_html($media['alt_text']) ?>">
<p><button type="button" class="media-save primary">Save details</button> <button type="button" class="media-delete danger">Delete image</button></p>
</article><?php endforeach; ?>
</div>
<p id="media-empty" class="muted" <?= $siteMedia ? 'hidden' : '' ?>>No custom images uploaded yet. Upload the official logo, real photos for each homepage slide, and school gallery photos.</p>
</section>
<script id="website-content-default" type="application/json"><?= json_encode($websiteContent, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<section class="card" id="staff-accounts">
<h2>Staff accounts</h2>
<p class="muted">Create staff accounts and assign each person only the access needed for their job. Share temporary passwords privately; staff can change them after signing in. Only a Director can create Director or Manager accounts.</p>
<form id="staff-account-form">
<div class="cms-fields">
<div><label for="staff-name">Staff name</label><input id="staff-name" name="name" required maxlength="120"></div>
<div><label for="staff-role">Role</label><select id="staff-role" name="role" required><?php if (($staff['role'] ?? '') === 'director'): ?><option value="director">Director</option><option value="manager">Manager</option><?php endif; ?><option value="registrar">Registrar</option><option value="teacher">Teacher</option><option value="school_supervisor">School supervisor</option><option value="education_office_chief">Education office chief</option></select></div>
<div><label for="staff-username">Username</label><input id="staff-username" name="username" required minlength="3" maxlength="40" pattern="[a-zA-Z0-9._\-]+" autocomplete="off"></div>
<div><label for="staff-password">Temporary password</label><input id="staff-password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
</div><p><button class="primary" type="submit">Create staff account</button></p><p id="staff-status" role="status" aria-live="polite"></p>
</form>
<?php if ($managedStaff): ?><div class="table-wrap"><table><thead><tr><th>Staff member</th><th>Role</th><th>Username</th><th>Created</th></tr></thead><tbody>
<?php foreach ($managedStaff as $account): ?><tr><td><?= escape_html($account['full_name']) ?></td><td><?= escape_html(ucwords(str_replace('_', ' ', $account['role']))) ?></td><td><?= escape_html($account['username']) ?></td><td><?= escape_html($account['created_at']) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php else: ?><p class="muted">No staff accounts have been created yet.</p><?php endif; ?>
</section>
<section class="card" id="course-assignments">
<h2>Teacher course assignments</h2>
<p class="muted">Assign a teacher to a grade, stream, and course. Teachers can enter scores only for their assigned courses.</p>
<?php if ($teachers): ?>
<form id="course-assignment-form">
<div class="cms-fields">
<div><label for="assignment-teacher">Teacher</label><select id="assignment-teacher" required><?php foreach ($teachers as $teacher): ?><option value="<?= (int) $teacher['id'] ?>"><?= escape_html($teacher['full_name'] . ' · ' . $teacher['username']) ?></option><?php endforeach; ?></select></div>
<div><label for="assignment-class">Grade / stream</label><select id="assignment-class" required></select></div>
<div><label for="assignment-course">Course</label><select id="assignment-course" required></select></div>
</div><p><button class="primary" type="submit">Assign course</button></p><p id="assignment-status" role="status" aria-live="polite"></p>
</form>
<?php else: ?><p class="muted">Create a teacher account before assigning courses.</p><?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Teacher</th><th>Class</th><th>Course</th><th>Action</th></tr></thead><tbody id="assignment-list">
<?php foreach ($courseAssignments as $assignment): ?><tr data-assignment-id="<?= (int) $assignment['id'] ?>"><td><?= escape_html($assignment['teacher_name']) ?><br><small><?= escape_html($assignment['username']) ?></small></td><td><?= (int) $assignment['grade'] ?><?= $assignment['stream'] !== '' ? ' · ' . escape_html($assignment['stream']) : '' ?></td><td><?= escape_html($assignment['course_name']) ?></td><td><button type="button" class="danger" data-remove-assignment="<?= (int) $assignment['id'] ?>">Remove</button></td></tr><?php endforeach; ?>
</tbody></table></div><p id="assignment-empty" class="muted" <?= $courseAssignments ? 'hidden' : '' ?>>No course assignments yet.</p>
</section>
<section class="card" id="timetable-manager">
<h2>Class timetable</h2>
<p class="muted">Add or update lessons for each class. A class or teacher cannot be scheduled for overlapping times. Teachers must already be assigned to the selected course.</p>
<form id="timetable-form">
<input type="hidden" id="timetable-id" value="">
<div class="cms-fields">
<div><label for="timetable-class">Grade / stream</label><select id="timetable-class" required></select></div>
<div><label for="timetable-course">Course</label><select id="timetable-course" required></select></div>
<div><label for="timetable-weekday">Day</label><select id="timetable-weekday" required><option value="1">Monday</option><option value="2">Tuesday</option><option value="3">Wednesday</option><option value="4">Thursday</option><option value="5">Friday</option><option value="6">Saturday</option></select></div>
<div><label for="timetable-period">Period</label><select id="timetable-period" required><?php for ($period = 1; $period <= 12; $period++): ?><option value="<?= $period ?>">Period <?= $period ?></option><?php endfor; ?></select></div>
<div><label for="timetable-start">Starts</label><input id="timetable-start" type="time" required></div>
<div><label for="timetable-end">Ends</label><input id="timetable-end" type="time" required></div>
<div><label for="timetable-room">Room</label><input id="timetable-room" maxlength="80"></div>
<div><label for="timetable-teacher">Teacher (optional)</label><select id="timetable-teacher"><option value="">Not assigned</option><?php foreach ($teachers as $teacher): ?><option value="<?= (int) $teacher['id'] ?>"><?= escape_html($teacher['full_name']) ?></option><?php endforeach; ?></select></div>
</div><p><button class="primary" type="submit">Save timetable lesson</button> <button type="button" id="timetable-cancel-edit" hidden>Cancel edit</button></p><p id="timetable-status" role="status" aria-live="polite"></p>
</form>
<div class="table-wrap"><table><thead><tr><th>Class</th><th>Day / period</th><th>Time</th><th>Course</th><th>Room</th><th>Teacher</th><th>Actions</th></tr></thead><tbody id="timetable-rows">
<?php foreach ($timetableEntries as $entry): ?>
<tr data-timetable="<?= escape_html(json_encode($entry, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
<td><?= (int) $entry['grade'] ?><?= $entry['stream'] !== '' ? ' · ' . escape_html($entry['stream']) : '' ?></td>
<td><?= ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'][(int) $entry['weekday'] - 1] ?> · <?= (int) $entry['period'] ?></td>
<td><?= escape_html(substr($entry['starts_at'], 0, 5)) ?>–<?= escape_html(substr($entry['ends_at'], 0, 5)) ?></td>
<td><?= escape_html($entry['course_name']) ?></td><td><?= escape_html($entry['room'] !== '' ? $entry['room'] : '—') ?></td>
<td><?= escape_html($entry['teacher_name'] ?? '—') ?></td>
<td><button type="button" data-edit-timetable>Edit</button> <button type="button" class="danger" data-delete-timetable="<?= (int) $entry['id'] ?>">Delete</button></td></tr>
<?php endforeach; if (!$timetableEntries): ?><tr><td colspan="7">No lessons have been scheduled yet.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<section class="card" id="homework-overview">
<h2>Homework oversight</h2>
<p class="muted">Review assignments and student submissions across classes. Teachers manage their own course assignments; directors and managers can remove inappropriate or outdated assignments.</p>
<div class="table-wrap"><table><thead><tr><th>Class / course</th><th>Assignment</th><th>Teacher</th><th>Due</th><th>Responses</th><th>Actions</th></tr></thead><tbody id="homework-overview-rows">
<?php foreach ($homeworkOverview as $assignment): ?><tr data-homework-id="<?= (int) $assignment['id'] ?>">
<td><?= (int) $assignment['grade'] ?><?= $assignment['stream'] !== '' ? ' · ' . escape_html($assignment['stream']) : '' ?><br><?= escape_html($assignment['course_name']) ?></td>
<td><strong><?= escape_html($assignment['title']) ?></strong><br><small><?= escape_html($assignment['instructions']) ?></small></td>
<td><?= escape_html($assignment['teacher_name']) ?></td><td><?= escape_html($assignment['due_date'] ?? 'No due date') ?></td>
<td><?= (int) $assignment['submission_count'] ?></td>
<td><button type="button" data-manager-view-submissions="<?= (int) $assignment['id'] ?>">View responses</button> <button type="button" class="danger" data-manager-delete-homework="<?= (int) $assignment['id'] ?>">Delete</button></td>
</tr><?php endforeach; if (!$homeworkOverview): ?><tr><td colspan="6">No teachers have posted homework assignments.</td></tr><?php endif; ?>
</tbody></table></div><div id="homework-overview-details" hidden></div><p id="homework-overview-status" role="status" aria-live="polite"></p>
</section>
<section class="card" id="result-reports">
<h2>Teacher reports for director review</h2>
<p class="muted">Teachers submit saved course marks here for review. Review a class report to approve and publish its students’ results, or return an individual result with feedback.</p>
<div class="table-wrap"><table><thead><tr><th>Class</th><th>Course</th><th>Academic year / semester</th><th>Students submitted</th><th>Teacher</th><th>Latest submission</th><th>Action</th></tr></thead><tbody>
<?php foreach ($resultReports as $report): ?>
<tr><td><?= (int) $report['grade'] ?><?= $report['stream'] !== '' ? ' · ' . escape_html($report['stream']) : '' ?></td>
<td><?= escape_html($report['course_name']) ?></td>
<td><?= escape_html($report['academic_year']) ?> · Semester <?= (int) $report['semester'] ?></td>
<td><?= (int) $report['submitted_count'] ?></td>
<td><?= escape_html($report['teachers'] ?? 'Former staff member') ?></td>
<td><?= escape_html($report['latest_submission'] ?? '') ?></td>
<td><button type="button" class="primary" data-review-report data-grade="<?= (int) $report['grade'] ?>" data-stream="<?= escape_html($report['stream']) ?>" data-course="<?= escape_html($report['course_name']) ?>" data-academic-year="<?= escape_html($report['academic_year']) ?>" data-semester="<?= (int) $report['semester'] ?>">Review</button></td></tr>
<?php endforeach; if (!$resultReports): ?><tr><td colspan="7">No teacher reports are waiting for review.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<section class="card" id="attendance-reports">
<h2>Attendance reports</h2>
<p class="muted">Review the teacher attendance register by class and date. Reports show only active, approved students whose attendance was recorded.</p>
<form id="attendance-report-form" class="cms-fields">
<div><label for="attendance-report-from">From</label><input id="attendance-report-from" type="date" value="<?= escape_html($attendanceFrom) ?>" required></div>
<div><label for="attendance-report-to">Through</label><input id="attendance-report-to" type="date" value="<?= escape_html($attendanceTo) ?>" required></div>
<div style="align-self:end"><button class="primary" type="submit">Load attendance report</button> <button type="button" id="attendance-report-export" hidden>Export CSV</button></div>
</form>
<p id="attendance-report-status" role="status" aria-live="polite"></p>
<div class="table-wrap"><table><thead><tr><th>Date</th><th>Class</th><th>Marked</th><th>Present</th><th>Absent</th><th>Late</th><th>Excused</th><th>Attendance rate</th><th>Teacher</th></tr></thead><tbody id="attendance-report-rows">
<?php foreach ($attendanceReports as $report): $eligible = (int) $report['marked_count'] - (int) $report['excused_count']; $rate = $eligible > 0 ? 100 * ((int) $report['present_count'] + (int) $report['late_count']) / $eligible : 0; ?>
<tr><td><?= escape_html($report['attendance_date']) ?></td><td><?= (int) $report['grade'] ?><?= $report['stream'] !== '' ? ' · ' . escape_html($report['stream']) : '' ?></td>
<td><?= (int) $report['marked_count'] ?></td><td><?= (int) $report['present_count'] ?></td><td><?= (int) $report['absent_count'] ?></td>
<td><?= (int) $report['late_count'] ?></td><td><?= (int) $report['excused_count'] ?></td><td><?= number_format($rate, 1) ?>%</td><td><?= escape_html($report['teachers'] ?? 'Former staff member') ?></td></tr>
<?php endforeach; if (!$attendanceReports): ?><tr><td colspan="9">No attendance reports in this date range.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<?php endif; ?>
<?php if (in_array(($staff['role'] ?? ''), ['director', 'manager', 'teacher'], true)): ?>
<section class="card" id="gradebook">
<h2>Course gradebook</h2>
<p class="muted">Enter scores out of Test 10, Assignment 10, Mid-exam 30, and Final exam 50. Teachers save drafts and submit them to the director; only a director or manager can approve and publish results to students.</p>
<?php if (($staff['role'] ?? '') === 'teacher' && !$courseAssignments): ?><p class="notice">No courses are assigned to your account yet. Ask the school manager to assign your classes.</p><?php endif; ?>
<?php if (($staff['role'] ?? '') === 'teacher' && $courseAssignments): ?><p class="muted">Your assigned courses: <?php foreach ($courseAssignments as $index => $assignment): ?><?= $index ? ' · ' : '' ?><?= (int) $assignment['grade'] ?><?= $assignment['stream'] !== '' ? escape_html($assignment['stream']) : '' ?> <?= escape_html($assignment['course_name']) ?><?php endforeach; ?></p><?php endif; ?>
<form id="gradebook-form">
<div class="cms-fields">
<div><label for="gradebook-class">Grade / stream</label><select id="gradebook-class" required></select></div>
<div><label for="gradebook-course">Course</label><select id="gradebook-course" required></select></div>
<div><label for="academic-year">Academic year</label><input id="academic-year" value="<?= escape_html($defaultAcademicYear) ?>" maxlength="20" required></div>
<div><label for="gradebook-semester">Semester</label><select id="gradebook-semester"><option value="1">Semester 1</option><option value="2">Semester 2</option></select></div>
</div><p><button class="primary" type="submit">Load students</button></p>
</form>
<?php if (in_array(($staff['role'] ?? ''), ['director', 'manager'], true)): ?><p><button type="button" class="primary" id="gradebook-export" hidden>Download course report (CSV)</button></p><?php endif; ?>
<p id="gradebook-status" role="status" aria-live="polite"></p>
<div class="table-wrap"><table><thead><tr><th>Student</th><th>Test /10</th><th>Assignment /10</th><th>Mid-exam /30</th><th>Final /50</th><th>Total /100</th><th>Status</th><th>Actions</th></tr></thead><tbody id="gradebook-rows"></tbody></table></div>
<p id="gradebook-empty" class="muted" hidden></p>
</section>
<section class="card" id="attendance-register">
<h2>Class attendance register</h2>
<p class="muted">Mark every active student as present, absent, late, or excused. Teachers can record attendance only for assigned classes. Saving updates that class register for the selected date.</p>
<form id="attendance-form">
<div class="cms-fields">
<div><label for="attendance-class">Grade / stream</label><select id="attendance-class" required></select></div>
<div><label for="attendance-date">Date</label><input id="attendance-date" type="date" value="<?= escape_html((new DateTimeImmutable('today'))->format('Y-m-d')) ?>" required></div>
</div><p><button class="primary" type="submit">Load class register</button></p>
</form>
<p id="attendance-status" role="status" aria-live="polite"></p>
<div class="table-wrap"><table><thead><tr><th>Student</th><th>Attendance status</th><th>Note (optional)</th></tr></thead><tbody id="attendance-rows"></tbody></table></div>
<p id="attendance-empty" class="muted" hidden></p>
<p><button type="button" class="primary" id="attendance-save" hidden>Save attendance</button></p>
</section>
<?php if (($staff['role'] ?? '') === 'teacher'): ?>
<section class="card" id="teacher-timetable">
<h2>My class timetable</h2>
<div class="cms-fields"><div><label for="teacher-timetable-class">Assigned class</label><select id="teacher-timetable-class"></select></div></div>
<p id="teacher-timetable-status" role="status" aria-live="polite"></p>
<div class="table-wrap"><table><thead><tr><th>Day</th><th>Period</th><th>Time</th><th>Course</th><th>Room</th><th>Teacher</th></tr></thead><tbody id="teacher-timetable-rows"></tbody></table></div>
</section>
<section class="card" id="teacher-homework">
<h2>Course homework</h2>
<p class="muted">Create or update assignments for courses assigned to you. Enrolled students can read the instructions and submit a written response in their portal.</p>
<form id="homework-form">
<input type="hidden" id="homework-id" value="">
<div class="cms-fields">
<div><label for="homework-class">Grade / stream</label><select id="homework-class" required></select></div>
<div><label for="homework-course">Course</label><select id="homework-course" required></select></div>
<div><label for="homework-title">Assignment title</label><input id="homework-title" maxlength="160" required></div>
<div><label for="homework-due">Due date (optional)</label><input id="homework-due" type="date"></div>
<div style="grid-column:1/-1"><label for="homework-instructions">Instructions</label><textarea id="homework-instructions" maxlength="10000" required></textarea></div>
</div><p><button class="primary" type="submit">Save assignment</button> <button type="button" id="homework-cancel-edit" hidden>Cancel edit</button></p><p id="homework-status" role="status" aria-live="polite"></p>
</form>
<div class="table-wrap"><table><thead><tr><th>Class / course</th><th>Assignment</th><th>Due</th><th>Responses</th><th>Actions</th></tr></thead><tbody id="homework-rows">
<?php foreach ($teacherHomework as $homework): ?><tr data-homework-id="<?= (int) $homework['id'] ?>" data-homework="<?= escape_html(json_encode($homework, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
<td><?= (int) $homework['grade'] ?><?= $homework['stream'] !== '' ? ' · ' . escape_html($homework['stream']) : '' ?><br><?= escape_html($homework['course_name']) ?></td>
<td><strong><?= escape_html($homework['title']) ?></strong><br><small><?= escape_html($homework['instructions']) ?></small></td>
<td><?= escape_html($homework['due_date'] ?? 'No due date') ?></td><td>—</td>
<td><button type="button" data-edit-homework>Edit</button> <button type="button" class="danger" data-delete-homework="<?= (int) $homework['id'] ?>">Delete</button> <button type="button" data-view-submissions="<?= (int) $homework['id'] ?>">Responses</button></td></tr>
<?php endforeach; if (!$teacherHomework): ?><tr><td colspan="5">No homework assignments have been posted.</td></tr><?php endif; ?>
</tbody></table></div>
<div id="homework-submissions" hidden></div>
</section>
<?php endif; ?>
<script id="course-catalog" type="application/json"><?= json_encode($courseCatalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script id="timetable-catalog" type="application/json"><?= json_encode($timetableEntries, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script id="staff-course-assignments" type="application/json"><?= json_encode($courseAssignments, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(() => {
    const catalog = JSON.parse(document.getElementById('course-catalog').textContent);
    const assignments = JSON.parse(document.getElementById('staff-course-assignments').textContent);
    const canManage = <?= in_array(($staff['role'] ?? ''), ['director', 'manager'], true) ? 'true' : 'false' ?>;
    let token = document.querySelector('input[name="csrf_token"]')?.value || '';
    const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[char]));
    const groupKey = group => `${group.grade}|${group.stream}`;
    const classes = canManage
        ? catalog
        : catalog.filter(group => assignments.some(item =>
            Number(item.grade) === group.grade && item.stream === group.stream));
    const fillClasses = select => {
        select.innerHTML = classes.map(group =>
            `<option value="${esc(groupKey(group))}">${esc(group.label)}</option>`).join('');
    };
    const fillCourses = (select, classSelect) => {
        const group = catalog.find(item => groupKey(item) === classSelect.value);
        const courses = group ? group.courses.filter(course => canManage || assignments.some(item =>
            Number(item.grade) === group.grade && item.stream === group.stream && item.course_name === course)) : [];
        select.innerHTML = courses.map(course => `<option value="${esc(course)}">${esc(course)}</option>`).join('');
    };
    async function request(action, payload) {
        const tokenResponse = await fetch('api.php?action=token', {credentials:'same-origin'});
        const tokenResult = await tokenResponse.json();
        if (!tokenResponse.ok || !tokenResult.ok) throw new Error(tokenResult.error || 'Could not refresh the session.');
        token = tokenResult.token;
        const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
            body:JSON.stringify({token,...payload})
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Request failed.');
        return result;
    }
    async function refreshToken() {
        const response = await fetch('api.php?action=token', {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Could not refresh the session.');
        token = result.token;
        document.querySelectorAll('input[name="csrf_token"]').forEach(input => input.value = token);
    }

    const assignmentForm = document.getElementById('course-assignment-form');
    if (assignmentForm) {
        const classSelect = document.getElementById('assignment-class');
        const courseSelect = document.getElementById('assignment-course');
        fillClasses(classSelect);
        fillCourses(courseSelect, classSelect);
        classSelect.addEventListener('change', () => fillCourses(courseSelect, classSelect));
        assignmentForm.addEventListener('submit', async event => {
            event.preventDefault();
            const [grade, stream] = classSelect.value.split('|');
            const status = document.getElementById('assignment-status');
            try {
                status.textContent = 'Saving assignment…';
                await request('assign-course', {
                    teacher_id:Number(document.getElementById('assignment-teacher').value),
                    grade:Number(grade),stream,course:courseSelect.value
                });
                await refreshToken();
                location.reload();
            } catch (error) {
                status.textContent = error.message;
                status.style.color = '#982222';
            }
        });
        document.getElementById('assignment-list').addEventListener('click', async event => {
            const button = event.target.closest('[data-remove-assignment]');
            if (!button || !confirm('Remove this teacher course assignment?')) return;
            try {
                await request('remove-course-assignment', {id:Number(button.dataset.removeAssignment)});
                button.closest('tr').remove();
                if (!document.querySelector('#assignment-list tr')) {
                    document.getElementById('assignment-empty').hidden = false;
                }
            } catch (error) {
                document.getElementById('assignment-status').textContent = error.message;
            }
        });
    }

    const gradebookForm = document.getElementById('gradebook-form');
    if (!gradebookForm) return;
    const classSelect = document.getElementById('gradebook-class');
    const courseSelect = document.getElementById('gradebook-course');
    const rows = document.getElementById('gradebook-rows');
    const status = document.getElementById('gradebook-status');
    const empty = document.getElementById('gradebook-empty');
    const exportButton = document.getElementById('gradebook-export');
    let loadedStudents = [];
    const stateLabels = {
        draft:'Draft', submitted:'Submitted to director', revision_requested:'Changes requested', published:'Published'
    };
    fillClasses(classSelect);
    fillCourses(courseSelect, classSelect);
    classSelect.addEventListener('change', () => fillCourses(courseSelect, classSelect));

    async function loadGradebook() {
        const [grade, stream] = classSelect.value.split('|');
        const query = new URLSearchParams({
            grade,stream,course:courseSelect.value,
            academic_year:document.getElementById('academic-year').value.trim(),
            semester:document.getElementById('gradebook-semester').value
        });
        const response = await fetch(`api.php?action=gradebook&${query}`, {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Gradebook request failed.');
        loadedStudents = result.students;
        rows.innerHTML = result.students.map(student => {
            const values = ['test_score','assignment_score','mid_exam_score','final_exam_score'];
            const maxima = [10,10,30,50];
            const scores = values.map(key => student[key] === null ? '' : student[key]);
            const hasResult = student.result_id !== null;
            const total = hasResult ? scores.reduce((sum, score) => sum + Number(score), 0).toFixed(2) : '—';
            const state = hasResult ? (stateLabels[student.status] || student.status) : 'Not entered';
            const inputs = values.map((key,index) =>
                `<td><input class="grade-score" data-score="${key}" type="number" min="0" max="${maxima[index]}" step="0.01" value="${esc(scores[index])}" aria-label="${key.replace('_score','')} score"></td>`
            ).join('');
            const reviewNote = student.review_note
                ? `<br><small>Director feedback: ${esc(student.review_note)}</small>` : '';
            const publishButton = canManage && hasResult && ['draft','submitted'].includes(student.status)
                ? `<button type="button" class="primary" data-publish-result="${Number(student.result_id)}">Approve &amp; publish</button>` : '';
            const revisionButton = canManage && hasResult && student.status === 'submitted'
                ? `<button type="button" data-request-revision="${Number(student.result_id)}">Request changes</button>` : '';
            const submitButton = !canManage && hasResult && ['draft','revision_requested'].includes(student.status)
                ? `<button type="button" class="primary" data-submit-result="${Number(student.result_id)}">Submit to director</button>` : '';
            return `<tr data-student-id="${Number(student.id)}" data-result-id="${hasResult ? Number(student.result_id) : ''}">
                <td>${esc(student.full_name)}<br><small>${esc(student.student_id)}</small>${reviewNote}</td>${inputs}
                <td data-total>${total}</td><td data-status>${esc(state)}</td>
                <td><button type="button" data-save-result>Save draft</button> ${submitButton} ${publishButton} ${revisionButton}</td></tr>`;
        }).join('');
        empty.hidden = result.students.length > 0;
        empty.textContent = result.students.length ? '' : 'No active students are approved for this class yet.';
        if (exportButton) exportButton.hidden = result.students.length === 0;
        status.textContent = `${result.students.length} student${result.students.length === 1 ? '' : 's'} loaded.`;
        status.style.color = '#14633a';
    }

    gradebookForm.addEventListener('submit', async event => {
        event.preventDefault();
        try {
            status.textContent = 'Loading students…';
            await loadGradebook();
        } catch (error) {
            rows.innerHTML = '';
            empty.hidden = true;
            status.textContent = error.message;
            status.style.color = '#982222';
        }
    });
    rows.addEventListener('input', event => {
        const row = event.target.closest('tr[data-student-id]');
        if (!row) return;
        const inputs = [...row.querySelectorAll('[data-score]')];
        if (inputs.every(input => input.value !== '')) {
            row.querySelector('[data-total]').textContent = inputs.reduce((sum,input) => sum + Number(input.value),0).toFixed(2);
        } else {
            row.querySelector('[data-total]').textContent = '—';
        }
    });
    rows.addEventListener('click', async event => {
        const row = event.target.closest('tr[data-student-id]');
        if (!row) return;
        try {
            if (event.target.closest('[data-save-result]')) {
                const values = {};
                row.querySelectorAll('[data-score]').forEach(input => {
                    if (input.value === '' || !input.reportValidity()) throw new Error('Enter every score within its allowed range.');
                    values[input.dataset.score] = Number(input.value);
                });
                status.textContent = 'Saving scores as draft…';
                await request('save-result', {
                    student_account_id:Number(row.dataset.studentId),
                    academic_year:document.getElementById('academic-year').value.trim(),
                    semester:Number(document.getElementById('gradebook-semester').value),
                    course:courseSelect.value,...values
                });
                await loadGradebook();
            } else if (event.target.closest('[data-submit-result]')) {
                if (!confirm('Submit this saved result to the director for review?')) return;
                await request('submit-result', {id:Number(row.dataset.resultId)});
                await loadGradebook();
            } else {
                const publishButton = event.target.closest('[data-publish-result]');
                if (publishButton) {
                    if (!confirm('Approve and publish this course result to the student?')) return;
                    await request('publish-result', {id:Number(publishButton.dataset.publishResult)});
                    await loadGradebook();
                    await refreshResultReports();
                } else {
                    const revisionButton = event.target.closest('[data-request-revision]');
                    if (!revisionButton) return;
                    const note = prompt('Explain what the teacher should correct:');
                    if (note === null) return;
                    if (!note.trim()) throw new Error('Enter feedback before requesting changes.');
                    await request('request-result-revision', {
                        id:Number(revisionButton.dataset.requestRevision),note:note.trim()
                    });
                    await loadGradebook();
                    await refreshResultReports();
                }
            }
        } catch (error) {
            status.textContent = error.message;
            status.style.color = '#982222';
        }
    });
    const reportList = document.querySelector('#result-reports tbody');
    async function refreshResultReports() {
        if (!reportList) return;
        const response = await fetch('api.php?action=result-reports', {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Teacher reports could not be refreshed.');
        reportList.innerHTML = result.reports.length ? result.reports.map(report => `
            <tr><td>${Number(report.grade)}${report.stream ? ` · ${esc(report.stream)}` : ''}</td>
                <td>${esc(report.course_name)}</td>
                <td>${esc(report.academic_year)} · Semester ${Number(report.semester)}</td>
                <td>${Number(report.submitted_count)}</td>
                <td>${esc(report.teachers || 'Former staff member')}</td>
                <td>${esc(report.latest_submission || '')}</td>
                <td><button type="button" class="primary" data-review-report data-grade="${Number(report.grade)}"
                    data-stream="${esc(report.stream)}" data-course="${esc(report.course_name)}"
                    data-academic-year="${esc(report.academic_year)}" data-semester="${Number(report.semester)}">Review</button></td></tr>
        `).join('') : '<tr><td colspan="7">No teacher reports are waiting for review.</td></tr>';
    }
    if (reportList) {
        reportList.addEventListener('click', event => {
            const button = event.target.closest('[data-review-report]');
            if (!button) return;
            classSelect.value = `${button.dataset.grade}|${button.dataset.stream}`;
            classSelect.dispatchEvent(new Event('change'));
            courseSelect.value = button.dataset.course;
            document.getElementById('academic-year').value = button.dataset.academicYear;
            document.getElementById('gradebook-semester').value = button.dataset.semester;
            document.getElementById('gradebook').scrollIntoView({behavior:'smooth'});
            gradebookForm.requestSubmit();
        });
    }
    if (exportButton) {
        const csvCell = value => {
            let text = String(value ?? '');
            if (/^[=+\-@\t\r]/.test(text)) text = `'${text}`;
            return `"${text.replace(/"/g, '""')}"`;
        };
        exportButton.addEventListener('click', () => {
            if (!loadedStudents.length) return;
            const headings = ['Student ID','Student name','Test /10','Assignment /10','Mid-exam /30','Final /50','Total /100','Review status','Director feedback'];
            const data = loadedStudents.map(student => {
                const hasResult = student.result_id !== null;
                const scores = ['test_score','assignment_score','mid_exam_score','final_exam_score']
                    .map(key => hasResult ? Number(student[key]) : '');
                const total = hasResult ? scores.reduce((sum, score) => sum + score, 0).toFixed(2) : '';
                return [
                    student.student_id,student.full_name,...scores,total,
                    hasResult ? (stateLabels[student.status] || student.status) : 'Not entered',
                    student.review_note || ''
                ];
            });
            const csv = [headings, ...data].map(row => row.map(csvCell).join(',')).join('\r\n');
            const file = new Blob(['\uFEFF',csv], {type:'text/csv;charset=utf-8'});
            const url = URL.createObjectURL(file);
            const link = document.createElement('a');
            const filename = [
                classSelect.value.replace('|','-'),courseSelect.value,
                document.getElementById('academic-year').value.trim(),
                `semester-${document.getElementById('gradebook-semester').value}`
            ].join('_').replace(/[^a-zA-Z0-9._-]/g,'-');
            link.href = url;
            link.download = `course-report-${filename}.csv`;
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        });
    }
})();
</script>
<script>
(() => {
    const form = document.getElementById('attendance-form');
    const classSelect = document.getElementById('attendance-class');
    const dateInput = document.getElementById('attendance-date');
    const rows = document.getElementById('attendance-rows');
    const status = document.getElementById('attendance-status');
    const empty = document.getElementById('attendance-empty');
    const saveButton = document.getElementById('attendance-save');
    const canManage = <?= in_array(($staff['role'] ?? ''), ['director', 'manager'], true) ? 'true' : 'false' ?>;
    const catalog = JSON.parse(document.getElementById('course-catalog').textContent);
    const assignments = JSON.parse(document.getElementById('staff-course-assignments').textContent);
    const groupKey = group => `${group.grade}|${group.stream}`;
    const classes = canManage ? catalog : catalog.filter(group => assignments.some(item =>
        Number(item.grade) === group.grade && item.stream === group.stream));
    const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[char]));
    classSelect.innerHTML = classes.map(group =>
        `<option value="${esc(groupKey(group))}">${esc(group.label)}</option>`).join('');
    let token = document.querySelector('input[name="csrf_token"]')?.value || '';
    async function request(action, payload) {
        const tokenResponse = await fetch('api.php?action=token', {credentials:'same-origin'});
        const tokenResult = await tokenResponse.json();
        if (!tokenResponse.ok || !tokenResult.ok) throw new Error(tokenResult.error || 'Could not refresh the session.');
        token = tokenResult.token;
        const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
            body:JSON.stringify({token,...payload})
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Attendance request failed.');
        return result;
    }
    async function loadRegister() {
        const [grade, stream] = classSelect.value.split('|');
        const query = new URLSearchParams({grade,stream,date:dateInput.value});
        const response = await fetch(`api.php?action=attendance-list&${query}`, {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Attendance register could not be loaded.');
        rows.innerHTML = result.students.map(student => `<tr data-student-id="${Number(student.id)}">
            <td>${esc(student.full_name)}<br><small>${esc(student.student_id)}</small></td>
            <td><select data-attendance-status required aria-label="Attendance status for ${esc(student.full_name)}">
                <option value="">Choose status</option>
                ${[['present','Present'],['absent','Absent'],['late','Late'],['excused','Excused']].map(([value,label]) =>
                    `<option value="${value}" ${student.status === value ? 'selected' : ''}>${label}</option>`).join('')}
            </select></td>
            <td><input data-attendance-note maxlength="250" value="${esc(student.note || '')}" aria-label="Attendance note for ${esc(student.full_name)}"></td>
        </tr>`).join('');
        empty.hidden = result.students.length > 0;
        empty.textContent = result.students.length ? '' : 'No active students are approved for this class yet.';
        saveButton.hidden = result.students.length === 0;
        status.textContent = `${result.students.length} student${result.students.length === 1 ? '' : 's'} loaded for ${dateInput.value}.`;
        status.style.color = '#14633a';
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        try {
            status.textContent = 'Loading class register…';
            await loadRegister();
        } catch (error) {
            status.textContent = error.message;
            status.style.color = '#982222';
        }
    });
    saveButton.addEventListener('click', async () => {
        const [grade, stream] = classSelect.value.split('|');
        const records = [];
        for (const row of rows.querySelectorAll('tr[data-student-id]')) {
            const select = row.querySelector('[data-attendance-status]');
            if (!select.value) {
                select.reportValidity();
                return;
            }
            records.push({
                student_id:Number(row.dataset.studentId),
                status:select.value,
                note:row.querySelector('[data-attendance-note]').value.trim()
            });
        }
        try {
            status.textContent = 'Saving attendance…';
            const result = await request('save-attendance', {
                grade:Number(grade),stream,date:dateInput.value,records
            });
            status.textContent = `Attendance saved for ${result.saved_count} students.`;
            status.style.color = '#14633a';
        } catch (error) {
            status.textContent = error.message;
            status.style.color = '#982222';
        }
    });
    const reportForm = document.getElementById('attendance-report-form');
    const reportRows = document.getElementById('attendance-report-rows');
    const reportStatus = document.getElementById('attendance-report-status');
    const exportButton = document.getElementById('attendance-report-export');
    let loadedReports = <?= json_encode($attendanceReports, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const reportQuery = async () => {
        const from = document.getElementById('attendance-report-from').value;
        const to = document.getElementById('attendance-report-to').value;
        const response = await fetch(`api.php?action=attendance-reports&${new URLSearchParams({from,to})}`, {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Attendance report could not be loaded.');
        loadedReports = result.reports;
        reportRows.innerHTML = loadedReports.length ? loadedReports.map(report => {
            const count = Number(report.marked_count);
            const eligible = count - Number(report.excused_count);
            const rate = eligible ? 100 * (Number(report.present_count) + Number(report.late_count)) / eligible : 0;
            return `<tr><td>${esc(report.attendance_date)}</td>
                <td>${Number(report.grade)}${report.stream ? ` · ${esc(report.stream)}` : ''}</td>
                <td>${count}</td><td>${Number(report.present_count)}</td><td>${Number(report.absent_count)}</td>
                <td>${Number(report.late_count)}</td><td>${Number(report.excused_count)}</td>
                <td>${rate.toFixed(1)}%</td><td>${esc(report.teachers || 'Former staff member')}</td></tr>`;
        }).join('') : '<tr><td colspan="9">No attendance reports in this date range.</td></tr>';
        exportButton.hidden = loadedReports.length === 0;
        reportStatus.textContent = `${loadedReports.length} class-day report${loadedReports.length === 1 ? '' : 's'} loaded.`;
        reportStatus.style.color = '#14633a';
    };
    if (reportForm) {
        reportForm.addEventListener('submit', async event => {
            event.preventDefault();
            try {
                reportStatus.textContent = 'Loading attendance reports…';
                await reportQuery();
            } catch (error) {
                reportStatus.textContent = error.message;
                reportStatus.style.color = '#982222';
            }
        });
        exportButton.addEventListener('click', () => {
            if (!loadedReports.length) return;
            const headings = ['Date','Grade','Stream','Marked','Present','Absent','Late','Excused','Attendance rate (%)','Teachers'];
            const data = loadedReports.map(report => {
                const count = Number(report.marked_count);
                const eligible = count - Number(report.excused_count);
                const rate = eligible ? 100 * (Number(report.present_count) + Number(report.late_count)) / eligible : 0;
                return [report.attendance_date,report.grade,report.stream,count,report.present_count,
                    report.absent_count,report.late_count,report.excused_count,rate.toFixed(1),report.teachers || ''];
            });
            const csvCell = value => {
                let text = String(value ?? '');
                if (/^[=+\-@\t\r]/.test(text)) text = `'${text}`;
                return `"${text.replace(/"/g,'""')}"`;
            };
            const blob = new Blob(['\uFEFF', [headings,...data].map(row => row.map(csvCell).join(',')).join('\r\n')],
                {type:'text/csv;charset=utf-8'});
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = `attendance-report-${document.getElementById('attendance-report-from').value}-${document.getElementById('attendance-report-to').value}.csv`;
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        });
    }

    const timetableForm = document.getElementById('timetable-form');
    if (timetableForm) {
        const timetableClass = document.getElementById('timetable-class');
        const timetableCourse = document.getElementById('timetable-course');
        const timetableRows = document.getElementById('timetable-rows');
        const timetableStatus = document.getElementById('timetable-status');
        const fillTimetableCourses = () => {
            const group = catalog.find(item => groupKey(item) === timetableClass.value);
            timetableCourse.innerHTML = (group ? group.courses : []).map(course =>
                `<option value="${esc(course)}">${esc(course)}</option>`).join('');
        };
        timetableClass.innerHTML = catalog.map(group =>
            `<option value="${esc(groupKey(group))}">${esc(group.label)}</option>`).join('');
        fillTimetableCourses();
        timetableClass.addEventListener('change', fillTimetableCourses);
        timetableForm.addEventListener('submit', async event => {
            event.preventDefault();
            const [grade, stream] = timetableClass.value.split('|');
            try {
                timetableStatus.textContent = 'Saving timetable lesson…';
                await request('save-timetable', {
                    id:Number(document.getElementById('timetable-id').value || 0),
                    grade:Number(grade),stream,course:timetableCourse.value,
                    weekday:Number(document.getElementById('timetable-weekday').value),
                    period:Number(document.getElementById('timetable-period').value),
                    starts_at:document.getElementById('timetable-start').value,
                    ends_at:document.getElementById('timetable-end').value,
                    room:document.getElementById('timetable-room').value.trim(),
                    teacher_id:document.getElementById('timetable-teacher').value
                });
                location.reload();
            } catch (error) {
                timetableStatus.textContent = error.message;
                timetableStatus.style.color = '#982222';
            }
        });
        timetableRows.addEventListener('click', async event => {
            const row = event.target.closest('tr[data-timetable]');
            if (!row) return;
            if (event.target.closest('[data-edit-timetable]')) {
                const entry = JSON.parse(row.dataset.timetable);
                document.getElementById('timetable-id').value = entry.id;
                timetableClass.value = `${entry.grade}|${entry.stream}`;
                fillTimetableCourses();
                timetableCourse.value = entry.course_name;
                document.getElementById('timetable-weekday').value = entry.weekday;
                document.getElementById('timetable-period').value = entry.period;
                document.getElementById('timetable-start').value = String(entry.starts_at).slice(0,5);
                document.getElementById('timetable-end').value = String(entry.ends_at).slice(0,5);
                document.getElementById('timetable-room').value = entry.room || '';
                document.getElementById('timetable-teacher').value = entry.teacher_id || '';
                document.querySelector('#timetable-form button[type="submit"]').textContent = 'Update timetable lesson';
                document.getElementById('timetable-cancel-edit').hidden = false;
                timetableForm.scrollIntoView({behavior:'smooth'});
            }
            const deleteButton = event.target.closest('[data-delete-timetable]');
            if (!deleteButton || !confirm('Delete this timetable lesson?')) return;
            try {
                await request('delete-timetable', {id:Number(deleteButton.dataset.deleteTimetable)});
                location.reload();
            } catch (error) {
                timetableStatus.textContent = error.message;
                timetableStatus.style.color = '#982222';
            }
        });
        document.getElementById('timetable-cancel-edit').addEventListener('click', () => location.reload());
    }

    const teacherTimetableClass = document.getElementById('teacher-timetable-class');
    if (teacherTimetableClass) {
        const timetableGroups = catalog.filter(group => assignments.some(item =>
            Number(item.grade) === group.grade && item.stream === group.stream));
        teacherTimetableClass.innerHTML = timetableGroups.map(group =>
            `<option value="${esc(groupKey(group))}">${esc(group.label)}</option>`).join('');
        const timetableRows = document.getElementById('teacher-timetable-rows');
        const timetableStatus = document.getElementById('teacher-timetable-status');
        const weekdays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        const loadClassTimetable = async () => {
            const [grade, stream] = teacherTimetableClass.value.split('|');
            const query = new URLSearchParams({grade,stream});
            const response = await fetch(`api.php?action=class-timetable&${query}`, {credentials:'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Class timetable could not be loaded.');
            timetableRows.innerHTML = result.timetable.length ? result.timetable.map(entry => `
                <tr><td>${weekdays[Number(entry.weekday)-1]}</td><td>${Number(entry.period)}</td>
                <td>${esc(String(entry.starts_at).slice(0,5))}–${esc(String(entry.ends_at).slice(0,5))}</td>
                <td>${esc(entry.course_name)}</td><td>${esc(entry.room || '—')}</td><td>${esc(entry.teacher_name || '—')}</td></tr>
            `).join('') : '<tr><td colspan="6">No timetable has been published for this class.</td></tr>';
            timetableStatus.textContent = `${result.timetable.length} lesson${result.timetable.length === 1 ? '' : 's'} loaded.`;
        };
        teacherTimetableClass.addEventListener('change', () => loadClassTimetable().catch(error => {
            timetableStatus.textContent = error.message;
            timetableStatus.style.color = '#982222';
        }));
        loadClassTimetable().catch(error => {
            timetableStatus.textContent = error.message;
            timetableStatus.style.color = '#982222';
        });
    }

    const homeworkForm = document.getElementById('homework-form');
    if (homeworkForm) {
        const homeworkClass = document.getElementById('homework-class');
        const homeworkCourse = document.getElementById('homework-course');
        const homeworkRows = document.getElementById('homework-rows');
        const homeworkStatus = document.getElementById('homework-status');
        const homeworkSubmissions = document.getElementById('homework-submissions');
        const fillHomeworkClasses = () => {
            const keys = [...new Set(assignments.map(item => `${Number(item.grade)}|${item.stream}`))];
            const groups = catalog.filter(group => keys.includes(groupKey(group)));
            homeworkClass.innerHTML = groups.map(group =>
                `<option value="${esc(groupKey(group))}">${esc(group.label)}</option>`).join('');
        };
        const fillHomeworkCourses = () => {
            const [grade, stream] = homeworkClass.value.split('|');
            const courses = assignments.filter(item =>
                Number(item.grade) === Number(grade) && item.stream === stream).map(item => item.course_name);
            homeworkCourse.innerHTML = [...new Set(courses)].map(course =>
                `<option value="${esc(course)}">${esc(course)}</option>`).join('');
        };
        fillHomeworkClasses();
        fillHomeworkCourses();
        homeworkClass.addEventListener('change', fillHomeworkCourses);
        async function refreshHomeworkCounts() {
            const response = await fetch('api.php?action=homework', {credentials:'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Homework assignments could not be loaded.');
            result.assignments.forEach(assignment => {
                const row = homeworkRows.querySelector(`[data-homework-id="${Number(assignment.id)}"]`);
                if (row) row.querySelector('td:nth-child(4)').textContent = `${Number(assignment.submission_count)} responses`;
            });
        }
        refreshHomeworkCounts().catch(error => {
            homeworkStatus.textContent = error.message;
            homeworkStatus.style.color = '#982222';
        });
        homeworkForm.addEventListener('submit', async event => {
            event.preventDefault();
            const [grade, stream] = homeworkClass.value.split('|');
            try {
                homeworkStatus.textContent = 'Saving homework…';
                await request('save-homework', {
                    id:Number(document.getElementById('homework-id').value || 0),
                    grade:Number(grade),stream,course:homeworkCourse.value,
                    title:document.getElementById('homework-title').value.trim(),
                    instructions:document.getElementById('homework-instructions').value.trim(),
                    due_date:document.getElementById('homework-due').value
                });
                location.reload();
            } catch (error) {
                homeworkStatus.textContent = error.message;
                homeworkStatus.style.color = '#982222';
            }
        });
        homeworkRows.addEventListener('click', async event => {
            const row = event.target.closest('tr[data-homework]');
            if (!row) return;
            if (event.target.closest('[data-edit-homework]')) {
                const assignment = JSON.parse(row.dataset.homework);
                document.getElementById('homework-id').value = assignment.id;
                homeworkClass.value = `${assignment.grade}|${assignment.stream}`;
                fillHomeworkCourses();
                homeworkCourse.value = assignment.course_name;
                document.getElementById('homework-title').value = assignment.title;
                document.getElementById('homework-instructions').value = assignment.instructions;
                document.getElementById('homework-due').value = assignment.due_date || '';
                homeworkForm.querySelector('button[type="submit"]').textContent = 'Update assignment';
                document.getElementById('homework-cancel-edit').hidden = false;
                homeworkForm.scrollIntoView({behavior:'smooth'});
                return;
            }
            const deleteButton = event.target.closest('[data-delete-homework]');
            if (deleteButton) {
                if (!confirm('Delete this homework assignment and its student responses?')) return;
                try {
                    await request('delete-homework', {id:Number(deleteButton.dataset.deleteHomework)});
                    location.reload();
                } catch (error) {
                    homeworkStatus.textContent = error.message;
                    homeworkStatus.style.color = '#982222';
                }
                return;
            }
            const responsesButton = event.target.closest('[data-view-submissions]');
            if (!responsesButton) return;
            try {
                const response = await fetch(`api.php?action=homework-submissions&id=${Number(responsesButton.dataset.viewSubmissions)}`,
                    {credentials:'same-origin'});
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.error || 'Responses could not be loaded.');
                homeworkSubmissions.hidden = false;
                homeworkSubmissions.innerHTML = `<h3>Student responses</h3>${result.submissions.length
                    ? result.submissions.map(submission => `<article class="cms-item">
                        <strong>${esc(submission.full_name)} · ${esc(submission.student_id)}</strong>
                        <small>Submitted ${esc(submission.submitted_at)}</small>
                        <p style="white-space:pre-wrap">${esc(submission.response_text)}</p></article>`).join('')
                    : '<p class="muted">No students have submitted a response yet.</p>'}`;
            } catch (error) {
                homeworkStatus.textContent = error.message;
                homeworkStatus.style.color = '#982222';
            }
        });
        document.getElementById('homework-cancel-edit').addEventListener('click', () => location.reload());
    }
    const homeworkOverviewRows = document.getElementById('homework-overview-rows');
    if (homeworkOverviewRows) {
        const detailPanel = document.getElementById('homework-overview-details');
        const overviewStatus = document.getElementById('homework-overview-status');
        homeworkOverviewRows.addEventListener('click', async event => {
            const deleteButton = event.target.closest('[data-manager-delete-homework]');
            if (deleteButton) {
                if (!confirm('Delete this homework assignment and all its student responses?')) return;
                try {
                    await request('delete-homework', {id:Number(deleteButton.dataset.managerDeleteHomework)});
                    location.reload();
                } catch (error) {
                    overviewStatus.textContent = error.message;
                    overviewStatus.style.color = '#982222';
                }
                return;
            }
            const button = event.target.closest('[data-manager-view-submissions]');
            if (!button) return;
            try {
                const response = await fetch(
                    `api.php?action=homework-submissions&id=${Number(button.dataset.managerViewSubmissions)}`,
                    {credentials:'same-origin'}
                );
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.error || 'Responses could not be loaded.');
                detailPanel.hidden = false;
                detailPanel.innerHTML = `<h3>Student responses</h3>${result.submissions.length
                    ? result.submissions.map(submission => `<article class="cms-item">
                        <strong>${esc(submission.full_name)} · ${esc(submission.student_id)}</strong>
                        <small>Submitted ${esc(submission.submitted_at)}</small>
                        <p style="white-space:pre-wrap">${esc(submission.response_text)}</p></article>`).join('')
                    : '<p class="muted">No students have submitted a response yet.</p>'}`;
            } catch (error) {
                overviewStatus.textContent = error.message;
                overviewStatus.style.color = '#982222';
            }
        });
    }
})();
</script>
<?php endif; ?>
<?php if (in_array(($staff['role'] ?? ''), ['director', 'manager', 'registrar'], true)): ?>
<section class="card" id="applications"><h2>Admission applications</h2><div class="table-wrap"><table><thead><tr><th>Reference / received</th><th>Applicant</th><th>Grade</th><th>Location</th><th>Guardian</th><th>Status / action</th></tr></thead><tbody>
<?php foreach ($applications as $application): ?><tr>
<td><strong><?= escape_html($application['reference']) ?></strong><br><small><?= escape_html($application['created_at']) ?></small></td>
<td><?= escape_html($application['first_name'] . ' ' . $application['father_name'] . ' ' . $application['grandfather_name']) ?><br><small><?= escape_html($application['sex']) ?> · <?= escape_html($application['birth_date_ec']) ?></small></td>
<td><?= (int) $application['grade'] ?><?= escape_html($application['stream']) ?></td>
<td><?= escape_html(implode(', ', array_filter([$application['region'], $application['zone'], $application['woreda']]))) ?><br><small>Previous school: <?= escape_html($application['previous_school']) ?></small></td>
<td><?= escape_html($application['guardian_name']) ?><br><?= escape_html($application['guardian_phone']) ?></td>
<td><form method="post" class="actions"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="action" value="application_status"><input type="hidden" name="id" value="<?= (int) $application['id'] ?>">
<select name="status"><?php foreach (['pending', 'approved', 'rejected'] as $status): ?><option value="<?= $status ?>" <?= $application['status'] === $status ? 'selected' : '' ?>><?= ucfirst($status) ?></option><?php endforeach; ?></select><button class="primary" type="submit">Save</button></form></td></tr>
<?php endforeach; if (!$applications): ?><tr><td colspan="6">No applications have been received yet.</td></tr><?php endif; ?>
</tbody></table></div></section>
<section class="card" id="messages"><h2>Contact messages</h2><div class="table-wrap"><table><thead><tr><th>Received</th><th>Name / phone</th><th>Message</th><th>Status</th></tr></thead><tbody>
<?php foreach ($messages as $message): ?><tr><td><?= escape_html($message['created_at']) ?></td><td><?= escape_html($message['name']) ?><br><?= escape_html($message['phone']) ?></td><td><?= nl2br(escape_html($message['message'])) ?></td><td>
<?php if (!(bool) $message['is_read']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><input type="hidden" name="action" value="message_read"><input type="hidden" name="id" value="<?= (int) $message['id'] ?>"><button type="submit">Mark read</button></form><?php else: ?>Read<?php endif; ?></td></tr>
<?php endforeach; if (!$messages): ?><tr><td colspan="4">No messages have been received yet.</td></tr><?php endif; ?>
</tbody></table></div></section>
<?php endif; ?>
</main><?php endif; ?>
<?php if ($staff): ?>
<script>
(() => {
    let token = document.querySelector('input[name="csrf_token"]')?.value || '';
    const status = (id, message, failed = false) => {
        const element = document.getElementById(id);
        if (element) {
            element.textContent = message;
            element.style.color = failed ? '#982222' : '#14633a';
        }
    };
    async function request(action, payload) {
        const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
            body:JSON.stringify({token,...payload})
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Request failed.');
        return result;
    }
    async function refreshToken() {
        const response = await fetch('api.php?action=token', {credentials:'same-origin'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Could not refresh the session.');
        token = result.token;
        document.querySelectorAll('input[name="csrf_token"]').forEach(input => input.value = token);
    }
    const passwordForm = document.getElementById('password-change-form');
    passwordForm.addEventListener('submit', async event => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(passwordForm));
        try {
            status('password-status', 'Updating password…');
            await request('change-password', data);
            passwordForm.reset();
            await refreshToken();
            status('password-status', 'Password updated successfully.');
        } catch (error) {
            status('password-status', error.message, true);
        }
    });
    const staffForm = document.getElementById('staff-account-form');
    if (staffForm) {
        staffForm.addEventListener('submit', async event => {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(staffForm));
            try {
                status('staff-status', 'Creating account…');
                await request('create-staff', data);
                staffForm.reset();
                await refreshToken();
                status('staff-status', 'Staff account created. Share its username and temporary password privately.');
            } catch (error) {
                status('staff-status', error.message, true);
            }
        });
    }
})();
</script>
<?php endif; ?>
<?php if ($staff && in_array(($staff['role'] ?? ''), ['director', 'manager'], true)): ?>
<script>
(() => {
    const form = document.getElementById('website-content-form');
    const fields = document.getElementById('website-content-fields');
    const status = document.getElementById('cms-status');
    const groups = document.getElementById('website-content-default');
    const csrf = document.querySelector('input[name="csrf_token"]')?.value || '';
    const labels = {
        identity:'School identity',home:'Homepage and highlights',about:'About the school',
        services:'Services',academics:'Academics',admissions:'Admissions',
        calendar:'Academic calendar',staff:'Staff directory',gallery:'School gallery',faq:'Frequently asked questions',
        news:'News and announcements',contact:'Contact details',
        name:'School name',region:'Region / education bureau',motto:'School motto',
        directorName:'Director name',directorMessage:'Director message',footerDescription:'Footer description',
        slides:'Homepage slides',stats:'Homepage statistics',title:'Title',description:'Description',
        value:'Value',label:'Label',intro:'About introduction',mission:'Mission',vision:'Vision',values:'Values',
        lead:'Section introduction',items:'Entries',icon:'Icon',courses:'Course groups',subjects:'Subjects and details',
        steps:'Admission steps',documents:'Required documents',events:'Calendar events',date:'Date',
        event:'Event',people:'Staff members',role:'Position / role',name:'Name',
        question:'Question',answer:'Answer',items:'Entries',address:'School address',
        phone:'Telephone',email:'Email',hours:'Office hours',socialLinks:'School social-media links',
        facebook:'Facebook page link',instagram:'Instagram profile link',telegram:'Telegram channel link',
        youtube:'YouTube channel link',tiktok:'TikTok profile link',x:'X profile link'
    };
    const templates = {
        'news.items':{title:'',date:'',description:''},
        'services.items':{icon:'📌',title:'',description:''},
        'academics.courses':{title:'',subjects:''},
        'calendar.events':{date:'',event:''},
        'staff.people':{name:'',role:''},
        'faq.items':{question:'',answer:''},
        'home.slides':{title:'',description:''},
        'home.stats':{value:'',label:''}
    };
    let content = JSON.parse(groups.textContent);
    if (!content.translations || typeof content.translations !== 'object' || Array.isArray(content.translations)) {
        content.translations = {am:{}};
    } else if (!content.translations.am || typeof content.translations.am !== 'object' || Array.isArray(content.translations.am)) {
        content.translations.am = {};
    }

    const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[char]));
    const readable = key => labels[key] || key.replace(/([a-z])([A-Z])/g,'$1 $2')
        .replace(/^./, char => char.toUpperCase());
    const field = (key, value, path) => {
        const id = 'content-' + path.replace(/[^A-Za-z0-9_-]/g,'-');
        if (path.startsWith('contact.socialLinks.')) {
            return `<div class="cms-field"><label for="${esc(id)}">${esc(readable(key))}</label><input id="${esc(id)}" type="url" data-content-path="${esc(path)}" maxlength="500" placeholder="https://..." value="${esc(value)}"></div>`;
        }
        const amId = id + '-am';
        const amValue = content.translations.am[path] || '';
        return `<div class="cms-field"><label for="${esc(id)}">English · ${esc(readable(key))}</label><textarea id="${esc(id)}" data-content-path="${esc(path)}" maxlength="2000">${esc(value)}</textarea><label for="${esc(amId)}">Amharic · ${esc(readable(key))}</label><textarea id="${esc(amId)}" data-translation-path="${esc(path)}" maxlength="2000">${esc(amValue)}</textarea></div>`;
    };

    function renderNode(key, value, path) {
        if (typeof value === 'string') return field(key, value, path);
        if (Array.isArray(value)) {
            const entries = value.map((item, index) => {
                const itemPath = `${path}.${index}`;
                const canRemove = path === 'news.items' || value.length > 1;
                const fieldsHtml = typeof item === 'string'
                    ? field(key, item, itemPath)
                    : Object.entries(item).map(([childKey, childValue]) =>
                        renderNode(childKey, childValue, `${itemPath}.${childKey}`)).join('');
                return `<article class="cms-item"><div class="cms-item-head"><span>${esc(readable(key))} ${index + 1}</span>
                    <button type="button" class="danger" data-remove-path="${esc(itemPath)}" ${canRemove ? '' : 'disabled title="Keep at least one entry in this section."'}>Delete entry</button></div>
                    <div class="cms-fields">${fieldsHtml}</div></article>`;
            }).join('');
            return `<div class="cms-list">${entries}<button type="button" data-add-path="${esc(path)}">Add entry</button></div>`;
        }
        if (value && typeof value === 'object') {
            return `<div class="cms-fields">${Object.entries(value).map(([childKey, childValue]) =>
                renderNode(childKey, childValue, `${path}.${childKey}`)).join('')}</div>`;
        }
        return '';
    }

    function renderEditor() {
        fields.innerHTML = Object.entries(content).filter(([group]) => group !== 'translations').map(([group, values]) =>
            `<fieldset class="cms-group"><legend>${esc(readable(group))}</legend>${renderNode(group, values, group)}</fieldset>`
        ).join('');
    }

    function assignPath(path, value) {
        const parts = path.split('.');
        let current = content;
        for (const part of parts.slice(0, -1)) current = current[part];
        current[parts[parts.length - 1]] = value;
    }

    function getPath(path) {
        return path.split('.').reduce((value, part) => value[part], content);
    }

    function removeTranslationEntries(listPath, removedIndex) {
        const next = {};
        const prefix = listPath + '.';
        for (const [path, value] of Object.entries(content.translations.am)) {
            if (!path.startsWith(prefix)) {
                next[path] = value;
                continue;
            }
            const relative = path.slice(prefix.length);
            const match = /^(\d+)(\.|$)/.exec(relative);
            if (!match) {
                next[path] = value;
                continue;
            }
            const index = Number(match[1]);
            if (index < removedIndex) next[path] = value;
            if (index > removedIndex) {
                next[prefix + (index - 1) + relative.slice(match[1].length)] = value;
            }
        }
        content.translations.am = next;
    }

    function notify(message, failed = false) {
        status.textContent = message;
        status.style.color = failed ? '#982222' : '#14633a';
    }

    async function request(action, payload) {
        const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            credentials:'same-origin',
            body:JSON.stringify({token:csrf,...payload})
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Request failed.');
        return result;
    }

    form.addEventListener('input', event => {
        if (event.target.matches('[data-content-path]')) {
            assignPath(event.target.dataset.contentPath, event.target.value);
        } else if (event.target.matches('[data-translation-path]')) {
            content.translations.am[event.target.dataset.translationPath] = event.target.value;
        }
    });
    form.addEventListener('click', event => {
        const addButton = event.target.closest('[data-add-path]');
        const removeButton = event.target.closest('[data-remove-path]');
        if (addButton) {
            const path = addButton.dataset.addPath;
            const list = getPath(path);
            const template = templates[path] || (list.length ? list[0] : '');
            list.push(JSON.parse(JSON.stringify(template)));
            renderEditor();
        } else if (removeButton) {
            const itemPath = removeButton.dataset.removePath.split('.');
            const index = Number(itemPath.pop());
            const listPath = itemPath.join('.');
            if (Number.isInteger(index) && confirm('Delete this website entry? Save your changes to publish the removal.')) {
                getPath(listPath).splice(index, 1);
                removeTranslationEntries(listPath, index);
                renderEditor();
            }
        }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        try {
            notify('Saving website changes…');
            await request('save-content', {content});
            notify('Website updated. Refresh the public page to see your changes.');
        } catch (error) {
            notify(error.message, true);
        }
    });

    const mediaLibrary = document.getElementById('media-library');
    const uploadForm = document.getElementById('image-upload-form');
    const mediaEmpty = document.getElementById('media-empty');
    const imageSlot = document.getElementById('image-slot');
    const replaceImageWrap = document.getElementById('replace-image-wrap');
    const replaceImage = document.getElementById('replace-image');
    const imageTitle = document.getElementById('image-title');
    imageSlot.addEventListener('change', () => {
        replaceImageWrap.hidden = imageSlot.value !== 'gallery';
        imageTitle.required = imageSlot.value === 'gallery';
        if (imageSlot.value !== 'gallery') replaceImage.value = '';
    });
    async function imageAction(action, payload) {
        const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
            method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',
            body:JSON.stringify({token:csrf,...payload})
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Image request failed.');
        return result;
    }
    uploadForm.addEventListener('submit', async event => {
        event.preventDefault();
        const data = new FormData(uploadForm);
        data.append('token', csrf);
        try {
            notify('Uploading image…');
            const response = await fetch('api.php?action=upload-image', {
                method:'POST',credentials:'same-origin',body:data
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Image upload failed.');
            location.reload();
        } catch (error) {
            notify(error.message, true);
        }
    });
    mediaLibrary.addEventListener('click', async event => {
        const card = event.target.closest('[data-media-id]');
        if (!card) return;
        const id = Number(card.dataset.mediaId);
        try {
            if (event.target.closest('.media-save')) {
                await imageAction('update-image', {
                    id,
                    title:card.querySelector('.media-title').value.trim(),
                    alt_text:card.querySelector('.media-alt').value.trim()
                });
                notify('Image details saved.');
            } else if (event.target.closest('.media-delete')
                && confirm('Permanently delete this image from the website?')) {
                await imageAction('delete-image', {id});
                card.remove();
                document.querySelector(`#replace-image option[value="${id}"]`)?.remove();
                if (!mediaLibrary.querySelector('[data-media-id]')) mediaEmpty.hidden = false;
                notify('Image deleted.');
            }
        } catch (error) {
            notify(error.message, true);
        }
    });
    renderEditor();
})();
</script>
<?php endif; ?>
</body></html>
