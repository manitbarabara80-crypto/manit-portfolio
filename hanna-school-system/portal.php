<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
require __DIR__ . '/database.php';
require __DIR__ . '/site-content-defaults.php';
require __DIR__ . '/school-academics.php';
start_app_session();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit('Your session expired. Reload the page and try again.');
    }
    unset($_SESSION['student']);
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    redirect_to('index.html');
}

$student = $_SESSION['student'] ?? null;
if (!$student) {
    redirect_to('index.html');
}

$account = ['student_id' => '', 'full_name' => '', 'reference' => '', 'grade' => 0, 'stream' => ''];
$subjects = [];
$publishedYears = [];
$resultsByCourse = [];
$attendanceRows = [];
$attendanceSummary = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0];
$announcements = [];
$selectedYear = '';
$selectedSemester = 1;
$average = null;
$passCount = 0;
$needsAttention = 0;
try {
    $statement = database()->prepare(
        "SELECT s.student_id, s.full_name, a.reference, a.grade, a.stream
         FROM student_accounts s JOIN admission_applications a ON a.id = s.application_id
         WHERE s.id = :id AND s.status = 'active' AND a.status = 'approved'"
    );
    $statement->execute(['id' => (int) $student['id']]);
    $account = $statement->fetch();
    if (!$account) {
        unset($_SESSION['student']);
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        redirect_to('index.html');
    }
    $subjects = school_subjects((int) $account['grade'], $account['stream']);

    $attendanceQuery = database()->prepare(
        'SELECT attendance_date, status, note
         FROM student_attendance
         WHERE student_account_id = :student_id
           AND attendance_date >= :from_date AND attendance_date <= :to_date
         ORDER BY attendance_date DESC
         LIMIT 180'
    );
    $attendanceQuery->execute([
        'student_id' => (int) $student['id'],
        'from_date' => (new DateTimeImmutable('today'))->modify('-364 days')->format('Y-m-d'),
        'to_date' => (new DateTimeImmutable('today'))->format('Y-m-d'),
    ]);
    $attendanceRows = $attendanceQuery->fetchAll();
    $attendanceCountQuery = database()->prepare(
        'SELECT status, COUNT(*) AS status_count FROM student_attendance
         WHERE student_account_id = :student_id
           AND attendance_date >= :from_date AND attendance_date <= :to_date
         GROUP BY status'
    );
    $attendanceCountQuery->execute([
        'student_id' => (int) $student['id'],
        'from_date' => (new DateTimeImmutable('today'))->modify('-364 days')->format('Y-m-d'),
        'to_date' => (new DateTimeImmutable('today'))->format('Y-m-d'),
    ]);
    foreach ($attendanceCountQuery->fetchAll() as $attendanceCount) {
        $attendanceSummary[$attendanceCount['status']] = (int) $attendanceCount['status_count'];
    }

    $yearQuery = database()->prepare(
        "SELECT DISTINCT academic_year FROM student_results
         WHERE student_account_id = :student_id AND status = 'published'
         ORDER BY academic_year DESC"
    );
    $yearQuery->execute(['student_id' => (int) $student['id']]);
    $publishedYears = $yearQuery->fetchAll(PDO::FETCH_COLUMN);
    $requestedYear = trim((string) ($_GET['academic_year'] ?? ''));
    $selectedYear = in_array($requestedYear, $publishedYears, true)
        ? $requestedYear
        : (is_string($publishedYears[0] ?? null) ? $publishedYears[0] : '');
    $requestedSemester = filter_var($_GET['semester'] ?? '1', FILTER_VALIDATE_INT);
    $selectedSemester = in_array($requestedSemester, [1, 2], true) ? $requestedSemester : 1;
    if ($selectedYear !== '') {
        $resultQuery = database()->prepare(
            "SELECT course_name, test_score, assignment_score, mid_exam_score, final_exam_score,
                    published_at, updated_at
             FROM student_results
             WHERE student_account_id = :student_id AND academic_year = :academic_year
               AND semester = :semester AND status = 'published'
             ORDER BY course_name"
        );
        $resultQuery->execute([
            'student_id' => (int) $student['id'],
            'academic_year' => $selectedYear,
            'semester' => $selectedSemester,
        ]);
        foreach ($resultQuery->fetchAll() as $result) {
            $result['total'] = (float) $result['test_score'] + (float) $result['assignment_score']
                + (float) $result['mid_exam_score'] + (float) $result['final_exam_score'];
            $resultsByCourse[$result['course_name']] = $result;
        }
        if ($resultsByCourse) {
            $scores = array_column($resultsByCourse, 'total');
            $average = array_sum($scores) / count($scores);
            foreach ($scores as $score) {
                if ($score >= 50) {
                    $passCount++;
                } else {
                    $needsAttention++;
                }
            }
        }
    }

    $content = default_site_content();
    $savedContent = database()->query('SELECT content_json FROM site_content WHERE id = 1')->fetchColumn();
    if (is_string($savedContent)) {
        $decodedContent = json_decode($savedContent, true);
        if (is_array($decodedContent)) {
            $decodedContent = normalize_site_content($decodedContent);
        }
        if (is_array($decodedContent) && validate_site_content($decodedContent, $content) === null) {
            $content = $decodedContent;
        }
    }
    $announcements = array_slice($content['news']['items'], 0, 5);
} catch (Throwable $error) {
    error_log('Hanna SRS student portal load failed: ' . $error->getMessage());
    http_response_code(503);
    $loadError = 'The student account could not be loaded. Please try again later.';
}
$gradeLabel = 'Grade ' . (int) $account['grade'];
if ($account['stream'] !== '') {
    $gradeLabel .= $account['stream'] === 'N' ? ' · Natural Science' : ' · Social Science';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Student account · Hanna Secondary School</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f1f4fa;color:#14213d;font:16px/1.5 system-ui,sans-serif}.top{background:#102e70;color:#fff;padding:16px max(24px,calc((100% - 1120px)/2));display:flex;align-items:center;gap:16px;flex-wrap:wrap;border-bottom:4px solid #f8b911}.brand{display:grid}.brand strong{font-size:18px}.brand span,.muted{color:#5b6785}.top .brand span{color:#d8e3ff;font-size:13px}.top nav{display:flex;gap:7px;flex-wrap:wrap}.top nav a{color:white;text-decoration:none;padding:7px 10px;border-radius:8px}.top nav a:hover{background:#ffffff20}.top .right{margin-left:auto;display:flex;align-items:center;gap:10px}.wrap{max-width:1120px;margin:28px auto;padding:0 20px}.card{background:#fff;border:1px solid #dbe3f2;border-radius:14px;padding:22px;margin-bottom:18px}.welcome{display:flex;justify-content:space-between;align-items:start;gap:12px;flex-wrap:wrap}h1{font-size:25px;margin:0 0 8px}h2{font-size:20px;margin:0 0 12px}h3{font-size:16px;margin:0 0 8px}.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(185px,1fr));gap:12px}.stat{background:#f8faff;border:1px solid #e4eaf5;border-radius:11px;padding:15px}.stat strong{display:block;color:#1e4fb0;font-size:21px}.stat span{font-size:12px;color:#5b6785}.toolbar{display:flex;align-items:end;gap:12px;flex-wrap:wrap}.toolbar>div{min-width:190px}label{display:block;font-size:13px;font-weight:800;margin:12px 0 5px}input,select{width:100%;font:inherit;padding:9px 11px;border:1px solid #ccd6e8;border-radius:8px;background:#fff;color:inherit}button,.btn{font:700 14px system-ui;padding:9px 14px;border:1px solid #dbe3f2;border-radius:8px;color:#14213d;background:#fff;cursor:pointer;text-decoration:none;display:inline-block}button.primary{background:#1e4fb0;color:#fff;border-color:#1e4fb0}.table-wrap{overflow:auto}table{width:100%;border-collapse:collapse;min-width:850px}th,td{text-align:left;padding:10px;border-bottom:1px solid #e5eaf3;vertical-align:middle}th{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#52617f;background:#f7f9fd}td{font-size:14px}.score{font-variant-numeric:tabular-nums}.total{font-weight:900;color:#14213d}.badge{display:inline-block;border-radius:99px;padding:3px 9px;font-size:12px;font-weight:800;white-space:nowrap}.pass{background:#e8f7ed;color:#14633a}.needs{background:#fff3dd;color:#8a5600}.pending{background:#eef1f7;color:#52617f}.notice,.error{padding:10px 12px;border-radius:8px}.notice{background:#e8f7ed;color:#14633a}.error{background:#fff0f0;color:#982222}.update{padding:12px 0;border-bottom:1px solid #e5eaf3}.update:last-child{border:0}.update p{margin:4px 0 0}#password-status{min-height:1.5em}.actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
@media print{body{background:#fff}.top nav,.top .right,.no-print,#account,#school-updates{display:none!important}.top{background:#fff;color:#14213d;border-bottom:2px solid #14213d;padding:12px 0}.top .brand span{color:#52617f}.wrap{max-width:none;margin:12px 0;padding:0}.card{box-shadow:none;border-color:#bbb;break-inside:avoid}.stats{grid-template-columns:repeat(4,1fr)}}
@media(max-width:700px){.top{padding:14px}.top .right{margin-left:0}.wrap{padding:0 12px;margin:14px auto}.card{padding:16px}.toolbar>div{width:100%}.top nav{order:3;width:100%}}
</style>
<link rel="stylesheet" href="school-theme.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Playfair+Display:wght@500;600;700;800&family=Noto+Sans+Ethiopic:wght@400;700&display=swap" rel="stylesheet">
</head>
<body>
<header class="top">
<div class="brand"><strong>Hanna Secondary School</strong><span>Student portal</span></div>
<nav aria-label="Student sections"><a href="#overview">Overview</a><a href="#results">Results</a><a href="#attendance">Attendance</a><a href="#timetable">Timetable</a><a href="#homework">Homework</a><a href="#school-updates">School updates</a><a href="#account">Account</a></nav>
<div class="right"><span><?= escape_html($account['full_name']) ?></span>
<form method="post"><input type="hidden" name="csrf_token" value="<?= escape_html(csrf_token()) ?>"><button type="submit">Sign out</button></form></div></header>
<main class="wrap">
<?php if (isset($loadError)): ?><p class="error"><?= escape_html($loadError) ?></p><?php endif; ?>
<section class="card" id="overview">
<div class="welcome"><div><h1>Welcome, <?= escape_html($account['full_name']) ?></h1><p class="muted">Your school account and published course results.</p></div><button class="primary no-print" type="button" onclick="window.print()">Print report card</button></div>
<div class="stats">
<div class="stat"><span>Student ID</span><strong><?= escape_html($account['student_id']) ?></strong></div>
<div class="stat"><span>Class</span><strong><?= escape_html($gradeLabel) ?></strong></div>
<div class="stat"><span>Admission reference</span><strong><?= escape_html($account['reference']) ?></strong></div>
<div class="stat"><span>Published courses this semester</span><strong><?= count($resultsByCourse) ?> / <?= count($subjects) ?></strong></div>
</div>
</section>
<section class="card" id="results">
<div class="welcome"><div><h2>Course results</h2><p class="muted">Only results officially published by the school are shown. Each course is out of 100 points.</p></div></div>
<form method="get" class="toolbar no-print">
<div><label for="academic-year">Academic year</label><select id="academic-year" name="academic_year" <?= $publishedYears ? '' : 'disabled' ?>>
<?php if ($publishedYears): foreach ($publishedYears as $year): ?><option value="<?= escape_html($year) ?>" <?= $selectedYear === $year ? 'selected' : '' ?>><?= escape_html($year) ?></option><?php endforeach; else: ?><option>No published results yet</option><?php endif; ?>
</select></div>
<div><label for="semester">Semester</label><select id="semester" name="semester"><option value="1" <?= $selectedSemester === 1 ? 'selected' : '' ?>>Semester 1</option><option value="2" <?= $selectedSemester === 2 ? 'selected' : '' ?>>Semester 2</option></select></div>
<button class="primary" type="submit" <?= $publishedYears ? '' : 'disabled' ?>>View results</button>
<span class="muted">Results pending approval will not appear here.</span>
</form>
<?php if ($average !== null): ?>
<div class="stats" style="margin:14px 0">
<div class="stat"><span>Semester average</span><strong><?= number_format($average, 2) ?>%</strong></div>
<div class="stat"><span>Courses passed</span><strong><?= $passCount ?></strong></div>
<div class="stat"><span>Needs attention</span><strong><?= $needsAttention ?></strong></div>
<div class="stat"><span>Course results published</span><strong><?= count($resultsByCourse) ?></strong></div>
</div>
<?php endif; ?>
<div class="table-wrap"><table><thead><tr><th>Course</th><th>Test /10</th><th>Assignment /10</th><th>Mid-exam /30</th><th>Final /50</th><th>Total /100</th><th>Result</th></tr></thead><tbody>
<?php foreach ($subjects as $course): $result = $resultsByCourse[$course] ?? null; ?>
<tr><td><strong><?= escape_html($course) ?></strong></td>
<?php if ($result): ?>
<td class="score"><?= number_format((float) $result['test_score'], 2) ?></td><td class="score"><?= number_format((float) $result['assignment_score'], 2) ?></td><td class="score"><?= number_format((float) $result['mid_exam_score'], 2) ?></td><td class="score"><?= number_format((float) $result['final_exam_score'], 2) ?></td>
<td class="score total"><?= number_format($result['total'], 2) ?></td><td><span class="badge <?= $result['total'] >= 50 ? 'pass' : 'needs' ?>"><?= $result['total'] >= 50 ? 'Pass' : 'Needs attention' ?></span></td>
<?php else: ?><td>—</td><td>—</td><td>—</td><td>—</td><td>—</td><td><span class="badge pending">Not published</span></td><?php endif; ?></tr>
<?php endforeach; if (!$subjects): ?><tr><td colspan="7">Your course list is not available. Please contact the registrar.</td></tr><?php endif; ?>
</tbody></table></div>
<?php if (!$resultsByCourse): ?><p class="muted">There are no published results for this semester yet. Please check again later or contact your teacher.</p><?php endif; ?>
</section>
<section class="card" id="attendance">
<h2>Attendance</h2>
<p class="muted">Attendance recorded by your teachers during the past year. Contact the school office if an entry needs correction.</p>
<div class="stats" style="margin:14px 0">
<div class="stat"><span>Present</span><strong><?= $attendanceSummary['present'] ?></strong></div>
<div class="stat"><span>Absent</span><strong><?= $attendanceSummary['absent'] ?></strong></div>
<div class="stat"><span>Late</span><strong><?= $attendanceSummary['late'] ?></strong></div>
<div class="stat"><span>Excused</span><strong><?= $attendanceSummary['excused'] ?></strong></div>
</div>
<div class="table-wrap"><table style="min-width:500px"><thead><tr><th>Date</th><th>Status</th><th>Teacher note</th></tr></thead><tbody>
<?php foreach ($attendanceRows as $attendance): ?><tr>
<td><?= escape_html($attendance['attendance_date']) ?></td>
<td><span class="badge <?= $attendance['status'] === 'present' ? 'pass' : ($attendance['status'] === 'absent' ? 'needs' : 'pending') ?>"><?= escape_html(ucfirst($attendance['status'])) ?></span></td>
<td><?= escape_html($attendance['note'] !== '' ? $attendance['note'] : '—') ?></td>
</tr><?php endforeach; ?>
<?php if (!$attendanceRows): ?><tr><td colspan="3">No attendance has been recorded yet.</td></tr><?php endif; ?>
</tbody></table></div>
</section>
<section class="card" id="timetable">
<h2>Class timetable</h2>
<p class="muted">Your published weekly class schedule.</p>
<p id="timetable-status" role="status" aria-live="polite"></p>
<div class="table-wrap"><table style="min-width:650px"><thead><tr><th>Day</th><th>Period</th><th>Time</th><th>Course</th><th>Room</th><th>Teacher</th></tr></thead><tbody id="student-timetable-rows"><tr><td colspan="6">Loading your class timetable…</td></tr></tbody></table></div>
</section>
<section class="card" id="homework">
<h2>Course homework</h2>
<p class="muted">Read your teacher’s instructions and submit a written response. You can update your response before the due date.</p>
<p id="homework-status" role="status" aria-live="polite"></p>
<div id="student-homework-list"><p class="muted">Loading your class assignments…</p></div>
</section>
<section class="card" id="school-updates">
<h2>School updates</h2>
<?php foreach ($announcements as $announcement): ?><article class="update"><strong><?= escape_html($announcement['title']) ?></strong><?php if ($announcement['date'] !== ''): ?> <small>· <?= escape_html($announcement['date']) ?></small><?php endif; ?><p><?= escape_html($announcement['description']) ?></p></article><?php endforeach; ?>
</section>
<section class="card" id="account">
<h2>Account security</h2>
<p class="muted">Keep your password private. Passwords must contain at least 12 characters.</p>
<form id="password-change-form">
<label for="current-password">Current password</label><input id="current-password" name="current_password" type="password" required autocomplete="current-password">
<label for="new-password">New password</label><input id="new-password" name="new_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<label for="confirm-password">Confirm new password</label><input id="confirm-password" name="confirm_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
<p><button class="primary" type="submit">Update password</button></p><p id="password-status" role="status" aria-live="polite"></p>
</form>
</section>
<p class="muted no-print"><a href="index.html">Back to school website</a> · For fees or registration help, contact the registrar’s office.</p>
</main>
<script>
(() => {
    const form = document.getElementById('password-change-form');
    const status = document.getElementById('password-status');
    let token = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    form.addEventListener('submit', async event => {
        event.preventDefault();
        status.className = '';
        status.textContent = 'Updating password…';
        try {
            const response = await fetch('api.php?action=change-password', {
                method:'POST',
                headers:{'Content-Type':'application/json'},
                credentials:'same-origin',
                body:JSON.stringify({token,...Object.fromEntries(new FormData(form))})
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Password update failed.');
            form.reset();
            const tokenResponse = await fetch('api.php?action=token', {credentials:'same-origin'});
            const tokenResult = await tokenResponse.json();
            if (!tokenResponse.ok || !tokenResult.ok) throw new Error(tokenResult.error || 'Session refresh failed.');
            token = tokenResult.token;
            status.className = 'notice';
            status.textContent = 'Password updated successfully.';
        } catch (error) {
            status.className = 'error';
            status.textContent = error.message;
        }
    });
})();
</script>
<script>
(() => {
    const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[char]));
    const timetableRows = document.getElementById('student-timetable-rows');
    const timetableStatus = document.getElementById('timetable-status');
    const weekdays = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    fetch('api.php?action=class-timetable', {credentials:'same-origin'}).then(async response => {
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Class timetable could not be loaded.');
        timetableRows.innerHTML = result.timetable.length ? result.timetable.map(entry => `
            <tr><td>${weekdays[Number(entry.weekday)-1]}</td><td>${Number(entry.period)}</td>
                <td>${esc(String(entry.starts_at).slice(0,5))}–${esc(String(entry.ends_at).slice(0,5))}</td>
                <td>${esc(entry.course_name)}</td><td>${esc(entry.room || '—')}</td><td>${esc(entry.teacher_name || '—')}</td></tr>
        `).join('') : '<tr><td colspan="6">The school has not published your timetable yet.</td></tr>';
        timetableStatus.textContent = `${result.timetable.length} lesson${result.timetable.length === 1 ? '' : 's'} scheduled.`;
    }).catch(error => {
        timetableRows.innerHTML = '<tr><td colspan="6">Your timetable is temporarily unavailable. Please try again later.</td></tr>';
        timetableStatus.textContent = error.message;
        timetableStatus.className = 'error';
    });

    const homeworkList = document.getElementById('student-homework-list');
    const homeworkStatus = document.getElementById('homework-status');
    fetch('api.php?action=homework', {credentials:'same-origin'}).then(async response => {
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Class homework could not be loaded.');
        homeworkList.innerHTML = result.assignments.length ? result.assignments.map(assignment => `
            <article class="update" data-homework-id="${Number(assignment.id)}">
                <h3>${esc(assignment.course_name)} · ${esc(assignment.title)}</h3>
                <p class="muted">Teacher: ${esc(assignment.teacher_name || 'School teacher')}
                    · Due: ${esc(assignment.due_date || 'No due date')}</p>
                <p style="white-space:pre-wrap">${esc(assignment.instructions)}</p>
                <form data-homework-form="${Number(assignment.id)}">
                    <label for="homework-response-${Number(assignment.id)}">Your response</label>
                    <textarea id="homework-response-${Number(assignment.id)}" name="response_text"
                        maxlength="10000" required>${esc(assignment.response_text || '')}</textarea>
                    <button class="primary" type="submit">${assignment.submitted_at ? 'Update response' : 'Submit response'}</button>
                    <small>${assignment.submitted_at ? `Last submitted: ${esc(assignment.submitted_at)}` : 'Not submitted yet'}</small>
                </form>
            </article>
        `).join('') : '<p class="muted">Your teachers have not posted homework yet.</p>';
    }).catch(error => {
        homeworkList.innerHTML = '<p class="error">Class homework is temporarily unavailable. Please try again later.</p>';
        homeworkStatus.textContent = error.message;
    });
    homeworkList.addEventListener('submit', async event => {
        const form = event.target.closest('form[data-homework-form]');
        if (!form) return;
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        homeworkStatus.textContent = 'Submitting your response…';
        try {
            const tokenResponse = await fetch('api.php?action=token', {credentials:'same-origin'});
            const tokenResult = await tokenResponse.json();
            if (!tokenResponse.ok || !tokenResult.ok) throw new Error(tokenResult.error || 'Could not refresh the session.');
            const response = await fetch('api.php?action=submit-homework', {
                method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin',
                body:JSON.stringify({
                    token:tokenResult.token,
                    homework_id:Number(form.dataset.homeworkForm),
                    response_text:form.elements.response_text.value.trim()
                })
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Homework response could not be saved.');
            homeworkStatus.className = 'notice';
            homeworkStatus.textContent = 'Your homework response was submitted.';
            button.textContent = 'Update response';
            form.querySelector('small').textContent = 'Response saved.';
        } catch (error) {
            homeworkStatus.className = 'error';
            homeworkStatus.textContent = error.message;
        } finally {
            button.disabled = false;
        }
    });
})();
</script>
</body>
</html>
