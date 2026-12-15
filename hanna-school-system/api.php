<?php
declare(strict_types=1);

require __DIR__ . '/app.php';
require __DIR__ . '/database.php';
require __DIR__ . '/site-content-defaults.php';
require __DIR__ . '/school-academics.php';
require __DIR__ . '/school-results.php';
require __DIR__ . '/school-attendance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function input_text(array $input, string $key, int $maxLength, bool $required = true): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) && !is_int($value)) {
        respond(['ok' => false, 'error' => 'Please check the form and try again.'], 422);
    }
    $value = trim((string) $value);
    if (($required && $value === '') || mb_strlen($value) > $maxLength) {
        respond(['ok' => false, 'error' => 'Please check required fields and their length.'], 422);
    }
    return $value;
}

function score_input(array $input, string $key, float $maximum): float
{
    $value = $input[$key] ?? null;
    if ((!is_string($value) && !is_int($value) && !is_float($value))
        || !is_numeric($value) || !is_finite((float) $value)
        || (float) $value < 0 || (float) $value > $maximum) {
        respond(['ok' => false, 'error' => 'Enter valid scores within each course-component maximum.'], 422);
    }
    return round((float) $value, 2);
}

start_app_session();
$action = $_GET['action'] ?? '';

if ($action === 'site-content' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $pdo = database();
        $content = default_site_content();
        $saved = $pdo->query('SELECT content_json FROM site_content WHERE id = 1')->fetchColumn();
        if (is_string($saved)) {
            $decoded = json_decode($saved, true);
            if (is_array($decoded)) {
                $decoded = normalize_site_content($decoded);
            }
            if (is_array($decoded) && validate_site_content($decoded, $content) === null) {
                $content = $decoded;
            }
        }
        $media = $pdo->query(
            'SELECT id, slot, filename, title, alt_text, mime_type
             FROM site_media ORDER BY created_at, id'
        )->fetchAll();
        foreach ($media as &$item) {
            $item['url'] = 'uploads/images/' . $item['filename'];
            unset($item['filename'], $item['mime_type']);
        }
        unset($item);
        respond(['ok' => true, 'content' => $content, 'media' => $media]);
    } catch (Throwable $error) {
        error_log('Hanna SRS content load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'Website content is temporarily unavailable.'], 503);
    }
}

if ($action === 'token' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    respond(['ok' => true, 'token' => csrf_token()]);
}

if ($action === 'gradebook' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $staff = $_SESSION['staff'] ?? null;
    if (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager', 'teacher'], true)) {
        respond(['ok' => false, 'error' => 'Sign in with an authorized staff account to access the gradebook.'], 403);
    }
    $grade = filter_var($_GET['grade'] ?? null, FILTER_VALIDATE_INT);
    $semester = filter_var($_GET['semester'] ?? null, FILTER_VALIDATE_INT);
    $stream = (string) ($_GET['stream'] ?? '');
    $course = trim((string) ($_GET['course'] ?? ''));
    $academicYear = trim((string) ($_GET['academic_year'] ?? ''));
    if (!$grade || !in_array($semester, [1, 2], true)
        || !preg_match('/^[0-9]{4}([ -]?[A-Za-z.]{1,6})?$/', $academicYear)
        || mb_strlen($academicYear) > 20 || !valid_school_course($grade, $stream, $course)) {
        respond(['ok' => false, 'error' => 'Choose a valid class, course, academic year, and semester.'], 422);
    }
    try {
        $pdo = database();
        if (($staff['role'] ?? '') === 'teacher') {
            $assignment = $pdo->prepare(
                'SELECT id FROM teacher_course_assignments
                 WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream AND course_name = :course'
            );
            $assignment->execute([
                'teacher_id' => (int) $staff['id'],
                'grade' => $grade,
                'stream' => $stream,
                'course' => $course,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'You are not assigned to teach this class and course.'], 403);
            }
        }
        $statement = $pdo->prepare(
            "SELECT s.id, s.student_id, s.full_name, r.id AS result_id,
                    r.test_score, r.assignment_score, r.mid_exam_score, r.final_exam_score,
                    r.status, r.review_note, r.submitted_at
             FROM student_accounts s
             JOIN admission_applications a ON a.id = s.application_id
             LEFT JOIN student_results r
               ON r.student_account_id = s.id AND r.academic_year = :academic_year
              AND r.semester = :semester AND r.course_name = :course_name
             WHERE s.status = 'active' AND a.status = 'approved'
               AND a.grade = :grade AND a.stream = :stream
             ORDER BY s.full_name, s.student_id"
        );
        $statement->execute([
            'academic_year' => $academicYear,
            'semester' => $semester,
            'course_name' => $course,
            'grade' => $grade,
            'stream' => $stream,
        ]);
        respond(['ok' => true, 'students' => $statement->fetchAll()]);
    } catch (Throwable $error) {
        error_log('Hanna SRS gradebook load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'The gradebook could not be loaded. Check the database connection.'], 503);
    }
}

if ($action === 'attendance-list' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $staff = $_SESSION['staff'] ?? null;
    if (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager', 'teacher'], true)) {
        respond(['ok' => false, 'error' => 'Sign in with an authorized staff account to access attendance.'], 403);
    }
    $grade = filter_var($_GET['grade'] ?? null, FILTER_VALIDATE_INT);
    $stream = (string) ($_GET['stream'] ?? '');
    $date = (string) ($_GET['date'] ?? '');
    if (!$grade || !in_array($grade, [9, 10, 11, 12], true)
        || !valid_school_course($grade, $stream, school_subjects($grade, $stream)[0] ?? '')
        || !valid_attendance_date($date)) {
        respond(['ok' => false, 'error' => 'Choose a valid class and a date within the past year.'], 422);
    }
    try {
        $pdo = database();
        if (($staff['role'] ?? '') === 'teacher') {
            $assignment = $pdo->prepare(
                'SELECT id FROM teacher_course_assignments
                 WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream LIMIT 1'
            );
            $assignment->execute([
                'teacher_id' => (int) $staff['id'],
                'grade' => $grade,
                'stream' => $stream,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'You are not assigned to this class.'], 403);
            }
        }
        $students = $pdo->prepare(
            "SELECT student.id, student.student_id, student.full_name,
                    attendance.status, attendance.note
             FROM student_accounts student
             JOIN admission_applications admission ON admission.id = student.application_id
             LEFT JOIN student_attendance attendance
               ON attendance.student_account_id = student.id AND attendance.attendance_date = :attendance_date
             WHERE student.status = :student_status AND admission.status = :application_status
               AND admission.grade = :grade AND admission.stream = :stream
             ORDER BY student.full_name, student.student_id"
        );
        $students->execute([
            'attendance_date' => $date,
            'student_status' => 'active',
            'application_status' => 'approved',
            'grade' => $grade,
            'stream' => $stream,
        ]);
        respond(['ok' => true, 'students' => $students->fetchAll()]);
    } catch (Throwable $error) {
        error_log('Hanna SRS attendance roster load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'The attendance roster could not be loaded. Check the database connection.'], 503);
    }
}

if ($action === 'attendance-reports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $staff = $_SESSION['staff'] ?? null;
    if (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager'], true)) {
        respond(['ok' => false, 'error' => 'Only a director or manager can view attendance reports.'], 403);
    }
    $from = (string) ($_GET['from'] ?? '');
    $to = (string) ($_GET['to'] ?? '');
    if (!valid_attendance_date($from) || !valid_attendance_date($to)
        || $from > $to || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 92) {
        respond(['ok' => false, 'error' => 'Choose a valid date range of up to 93 days.'], 422);
    }
    try {
        respond(['ok' => true, 'reports' => attendance_class_report(database(), $from, $to)]);
    } catch (Throwable $error) {
        error_log('Hanna SRS attendance report load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'Attendance reports could not be loaded. Check the database connection.'], 503);
    }
}

if ($action === 'class-timetable' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $student = $_SESSION['student'] ?? null;
    $staff = $_SESSION['staff'] ?? null;
    if (!$student && (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager', 'teacher'], true))) {
        respond(['ok' => false, 'error' => 'Sign in to view the class timetable.'], 403);
    }
    $grade = filter_var($_GET['grade'] ?? null, FILTER_VALIDATE_INT);
    $stream = (string) ($_GET['stream'] ?? '');
    if ($student) {
        try {
            $classQuery = database()->prepare(
                "SELECT admission.grade, admission.stream
                 FROM student_accounts account
                 JOIN admission_applications admission ON admission.id = account.application_id
                 WHERE account.id = :student_id AND account.status = :student_status
                   AND admission.status = :application_status"
            );
            $classQuery->execute([
                'student_id' => (int) $student['id'],
                'student_status' => 'active',
                'application_status' => 'approved',
            ]);
            $studentClass = $classQuery->fetch();
            if (!$studentClass) {
                respond(['ok' => false, 'error' => 'Your approved student class could not be found.'], 403);
            }
            $grade = (int) $studentClass['grade'];
            $stream = $studentClass['stream'];
        } catch (Throwable $error) {
            error_log('Hanna SRS student timetable class load failed: ' . $error->getMessage());
            respond(['ok' => false, 'error' => 'The class timetable could not be loaded.'], 503);
        }
    }
    if (!$grade || !in_array($grade, [9, 10, 11, 12], true)
        || !valid_school_course($grade, $stream, school_subjects($grade, $stream)[0] ?? '')) {
        respond(['ok' => false, 'error' => 'Choose a valid class to view its timetable.'], 422);
    }
    try {
        if ($staff && ($staff['role'] ?? '') === 'teacher') {
            $assignment = database()->prepare(
                'SELECT id FROM teacher_course_assignments
                 WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream LIMIT 1'
            );
            $assignment->execute([
                'teacher_id' => (int) $staff['id'],
                'grade' => $grade,
                'stream' => $stream,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'You are not assigned to this class.'], 403);
            }
        }
        $schedule = database()->prepare(
            'SELECT timetable.id, timetable.weekday, timetable.period, timetable.starts_at,
                    timetable.ends_at, timetable.course_name, timetable.room, teacher.full_name AS teacher_name
             FROM class_timetable timetable
             LEFT JOIN staff_users teacher ON teacher.id = timetable.teacher_id
             WHERE timetable.grade = :grade AND timetable.stream = :stream
             ORDER BY timetable.weekday, timetable.starts_at, timetable.period'
        );
        $schedule->execute(['grade' => $grade, 'stream' => $stream]);
        respond(['ok' => true, 'grade' => $grade, 'stream' => $stream, 'timetable' => $schedule->fetchAll()]);
    } catch (Throwable $error) {
        error_log('Hanna SRS timetable load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'The class timetable could not be loaded.'], 503);
    }
}

if ($action === 'homework' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $student = $_SESSION['student'] ?? null;
    $staff = $_SESSION['staff'] ?? null;
    if (!$student && (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager', 'teacher'], true))) {
        respond(['ok' => false, 'error' => 'Sign in to view class homework.'], 403);
    }
    try {
        if ($student) {
            $statement = database()->prepare(
                "SELECT homework.id, homework.course_name, homework.title, homework.instructions, homework.due_date,
                        homework.created_at, teacher.full_name AS teacher_name,
                        submission.response_text, submission.submitted_at
                 FROM student_accounts account
                 JOIN admission_applications admission ON admission.id = account.application_id
                 JOIN homework_assignments homework
                   ON homework.grade = admission.grade AND homework.stream = admission.stream
                 JOIN staff_users teacher ON teacher.id = homework.teacher_id
                 LEFT JOIN homework_submissions submission
                   ON submission.homework_id = homework.id AND submission.student_account_id = account.id
                 WHERE account.id = :student_id AND account.status = :student_status
                   AND admission.status = :application_status
                 ORDER BY homework.due_date IS NULL, homework.due_date, homework.created_at DESC
                 LIMIT 300"
            );
            $statement->execute([
                'student_id' => (int) $student['id'],
                'student_status' => 'active',
                'application_status' => 'approved',
            ]);
        } elseif (($staff['role'] ?? '') === 'teacher') {
            $statement = database()->prepare(
                'SELECT homework.id, homework.grade, homework.stream, homework.course_name, homework.title,
                        homework.instructions, homework.due_date, homework.created_at,
                        COUNT(DISTINCT submission.id) AS submission_count
                 FROM homework_assignments homework
                 LEFT JOIN homework_submissions submission ON submission.homework_id = homework.id
                 WHERE homework.teacher_id = :teacher_id
                 GROUP BY homework.id
                 ORDER BY homework.due_date IS NULL, homework.due_date, homework.created_at DESC
                 LIMIT 300'
            );
            $statement->execute(['teacher_id' => (int) $staff['id']]);
        } else {
            $statement = database()->query(
                'SELECT homework.id, homework.grade, homework.stream, homework.course_name, homework.title,
                        homework.instructions, homework.due_date, homework.created_at,
                        teacher.full_name AS teacher_name,
                        COUNT(DISTINCT submission.id) AS submission_count
                 FROM homework_assignments homework
                 JOIN staff_users teacher ON teacher.id = homework.teacher_id
                 LEFT JOIN homework_submissions submission ON submission.homework_id = homework.id
                 GROUP BY homework.id
                 ORDER BY homework.due_date IS NULL, homework.due_date, homework.created_at DESC
                 LIMIT 500'
            );
        }
        respond(['ok' => true, 'assignments' => $statement->fetchAll()]);
    } catch (Throwable $error) {
        error_log('Hanna SRS homework load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'Class homework could not be loaded.'], 503);
    }
}

if ($action === 'homework-submissions' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $staff = $_SESSION['staff'] ?? null;
    if (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager', 'teacher'], true)) {
        respond(['ok' => false, 'error' => 'Sign in with an authorized staff account to review submissions.'], 403);
    }
    $homeworkId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$homeworkId) {
        respond(['ok' => false, 'error' => 'Choose a homework assignment to review.'], 422);
    }
    try {
        $assignment = database()->prepare(
            'SELECT id, teacher_id, grade, stream, course_name FROM homework_assignments WHERE id = :id'
        );
        $assignment->execute(['id' => $homeworkId]);
        $homework = $assignment->fetch();
        if (!$homework) {
            respond(['ok' => false, 'error' => 'That homework assignment no longer exists.'], 404);
        }
        if (($staff['role'] ?? '') === 'teacher' && (int) $homework['teacher_id'] !== (int) $staff['id']) {
            respond(['ok' => false, 'error' => 'You can only review your own homework submissions.'], 403);
        }
        $submissions = database()->prepare(
            "SELECT student.student_id, student.full_name, submission.response_text, submission.submitted_at
             FROM homework_submissions submission
             JOIN student_accounts student ON student.id = submission.student_account_id
             JOIN admission_applications admission ON admission.id = student.application_id
             WHERE submission.homework_id = :homework_id
               AND student.status = :student_status AND admission.status = :application_status
               AND admission.grade = :grade AND admission.stream = :stream
             ORDER BY submission.submitted_at DESC, student.full_name"
        );
        $submissions->execute([
            'homework_id' => $homeworkId,
            'student_status' => 'active',
            'application_status' => 'approved',
            'grade' => (int) $homework['grade'],
            'stream' => $homework['stream'],
        ]);
        respond(['ok' => true, 'submissions' => $submissions->fetchAll()]);
    } catch (Throwable $error) {
        error_log('Hanna SRS homework submissions load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'Homework submissions could not be loaded.'], 503);
    }
}

if ($action === 'result-reports' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $staff = $_SESSION['staff'] ?? null;
    if (!$staff || !in_array($staff['role'] ?? '', ['director', 'manager'], true)) {
        respond(['ok' => false, 'error' => 'Only a director or manager can review teacher reports.'], 403);
    }
    try {
        $reports = submitted_result_reports(database());
        respond(['ok' => true, 'reports' => $reports]);
    } catch (Throwable $error) {
        error_log('Hanna SRS teacher report load failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'Teacher reports could not be loaded. Check the database connection.'], 503);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Method not allowed.'], 405);
}

if ($action === 'upload-image') {
    if (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true)) {
        respond(['ok' => false, 'error' => 'Only a director or manager can manage website images.'], 403);
    }
    if (!csrf_is_valid($_POST['token'] ?? null)) {
        respond(['ok' => false, 'error' => 'Your session expired. Reload the page and try again.'], 403);
    }
    if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        respond(['ok' => false, 'error' => 'Choose an image smaller than 5 MB and try again.'], 422);
    }
    $file = $_FILES['image'];
    if ($file['size'] < 1 || $file['size'] > 5 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        respond(['ok' => false, 'error' => 'Images must be smaller than 5 MB.'], 422);
    }
    $slot = $_POST['slot'] ?? '';
    if (!in_array($slot, ['logo', 'hero', 'hero_1', 'hero_2', 'hero_3', 'hero_4', 'hero_5', 'hero_6', 'hero_7', 'hero_8', 'gallery'], true)) {
        respond(['ok' => false, 'error' => 'Choose a valid image location.'], 422);
    }
    $replaceRaw = $_POST['replace_id'] ?? '';
    $replaceId = $replaceRaw === '' ? 0 : filter_var($replaceRaw, FILTER_VALIDATE_INT);
    if ($replaceId === false || $replaceId === null) {
        respond(['ok' => false, 'error' => 'Choose a valid gallery image to replace.'], 422);
    }
    if ($slot !== 'gallery' && $replaceId) {
        respond(['ok' => false, 'error' => 'Choose a gallery image only when replacing a gallery photo.'], 422);
    }
    $title = input_text($_POST, 'title', 120, $slot === 'gallery');
    $alt = input_text($_POST, 'alt_text', 180, false);
    $imageInfo = @getimagesize($file['tmp_name']);
    $mime = is_array($imageInfo) ? ($imageInfo['mime'] ?? '') : '';
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        respond(['ok' => false, 'error' => 'Use a JPEG, PNG, or WebP image. SVG and other file types are not supported.'], 422);
    }

    $uploadDirectory = __DIR__ . '/uploads/images';
    if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        respond(['ok' => false, 'error' => 'The image upload folder could not be created.'], 500);
    }
    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    $destination = $uploadDirectory . '/' . $filename;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        respond(['ok' => false, 'error' => 'The image could not be saved. Check folder permissions.'], 500);
    }

    try {
        $pdo = database();
        $oldFiles = [];
        $pdo->beginTransaction();
        if ($slot !== 'gallery') {
            $oldQuery = $pdo->prepare('SELECT filename FROM site_media WHERE slot = :slot');
            $oldQuery->execute(['slot' => $slot]);
            $oldFiles = $oldQuery->fetchAll(PDO::FETCH_COLUMN);
            $removeOld = $pdo->prepare('DELETE FROM site_media WHERE slot = :slot');
            $removeOld->execute(['slot' => $slot]);
        }
        if ($title === '') {
            $title = match ($slot) {
                'hero' => 'Shared homepage fallback',
                'hero_1' => 'Homepage slide 1',
                'hero_2' => 'Homepage slide 2',
                'hero_3' => 'Homepage slide 3',
                'hero_4' => 'Homepage slide 4',
                'hero_5' => 'Homepage slide 5',
                'hero_6' => 'Homepage slide 6',
                'hero_7' => 'Homepage slide 7',
                'hero_8' => 'Homepage slide 8',
                default => ucfirst($slot) . ' image',
            };
        }
        if ($slot === 'gallery' && $replaceId) {
            $existing = $pdo->prepare(
                'SELECT filename FROM site_media WHERE id = :id AND slot = :slot FOR UPDATE'
            );
            $existing->execute(['id' => $replaceId, 'slot' => 'gallery']);
            $oldFilename = $existing->fetchColumn();
            if (!is_string($oldFilename)) {
                $pdo->rollBack();
                @unlink($destination);
                respond(['ok' => false, 'error' => 'That gallery image no longer exists. Refresh and try again.'], 404);
            }
            $oldFiles[] = $oldFilename;
            $update = $pdo->prepare(
                'UPDATE site_media
                 SET filename = :filename, title = :title, alt_text = :alt_text,
                     mime_type = :mime_type, size_bytes = :size_bytes, uploaded_by = :uploaded_by
                 WHERE id = :id'
            );
            $update->execute([
                'filename' => $filename, 'title' => $title, 'alt_text' => $alt,
                'mime_type' => $mime, 'size_bytes' => (int) $file['size'],
                'uploaded_by' => (int) $_SESSION['staff']['id'], 'id' => $replaceId,
            ]);
            $id = $replaceId;
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO site_media (slot, filename, title, alt_text, mime_type, size_bytes, uploaded_by)
                 VALUES (:slot, :filename, :title, :alt_text, :mime_type, :size_bytes, :uploaded_by)'
            );
            $insert->execute([
                'slot' => $slot,
                'filename' => $filename,
                'title' => $title,
                'alt_text' => $alt,
                'mime_type' => $mime,
                'size_bytes' => (int) $file['size'],
                'uploaded_by' => (int) $_SESSION['staff']['id'],
            ]);
            $id = (int) $pdo->lastInsertId();
        }
        $pdo->commit();
        foreach ($oldFiles as $oldFile) {
            $oldPath = $uploadDirectory . '/' . basename((string) $oldFile);
            if (is_file($oldPath) && !@unlink($oldPath)) {
                error_log('Hanna SRS could not remove replaced image: ' . basename((string) $oldFile));
            }
        }
        respond(['ok' => true, 'id' => $id]);
    } catch (Throwable $error) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_file($destination)) {
            @unlink($destination);
        }
        error_log('Hanna SRS image upload failed: ' . $error->getMessage());
        respond(['ok' => false, 'error' => 'The image could not be added to the website. Check the database and upload-folder permissions.'], 503);
    }
}

$rawInput = file_get_contents('php://input');
if ($rawInput === false || strlen($rawInput) > 524288) {
    respond(['ok' => false, 'error' => 'The submitted form is too large.'], 413);
}
$input = json_decode($rawInput, true);
if (!is_array($input)) {
    respond(['ok' => false, 'error' => 'Invalid form submission.'], 400);
}
if (!csrf_is_valid($input['token'] ?? null)) {
    respond(['ok' => false, 'error' => 'Your session expired. Refresh the page and try again.'], 403);
}
if ($action === 'change-password' && !isset($_SESSION['staff']['id']) && !isset($_SESSION['student']['id'])) {
    respond(['ok' => false, 'error' => 'Sign in before changing your password.'], 401);
}
if (in_array($action, ['create-teacher', 'create-staff'], true)
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true))) {
    respond(['ok' => false, 'error' => 'Only a director or manager can create staff accounts.'], 403);
}
if (in_array($action, ['assign-course', 'remove-course-assignment', 'publish-result', 'request-result-revision'], true)
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true))) {
    respond(['ok' => false, 'error' => 'Only a director or manager can manage course assignments or publish results.'], 403);
}
if ($action === 'submit-result'
    && (!isset($_SESSION['staff']) || ($_SESSION['staff']['role'] ?? '') !== 'teacher')) {
    respond(['ok' => false, 'error' => 'Only an assigned teacher can submit course results for review.'], 403);
}
if ($action === 'save-attendance'
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager', 'teacher'], true))) {
    respond(['ok' => false, 'error' => 'Your account cannot record student attendance.'], 403);
}
if (in_array($action, ['save-timetable', 'delete-timetable'], true)
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true))) {
    respond(['ok' => false, 'error' => 'Only a director or manager can manage class timetables.'], 403);
}
if ($action === 'save-homework'
    && (!isset($_SESSION['staff']) || ($_SESSION['staff']['role'] ?? '') !== 'teacher')) {
    respond(['ok' => false, 'error' => 'Only teachers can create or update their homework assignments.'], 403);
}
if ($action === 'delete-homework'
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager', 'teacher'], true))) {
    respond(['ok' => false, 'error' => 'Your account cannot manage homework assignments.'], 403);
}
if ($action === 'submit-homework' && !isset($_SESSION['student']['id'])) {
    respond(['ok' => false, 'error' => 'Sign in as a student to submit homework.'], 403);
}
if ($action === 'save-result'
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager', 'teacher'], true))) {
    respond(['ok' => false, 'error' => 'Your account cannot edit student results.'], 403);
}
if (in_array($action, ['save-content', 'delete-image', 'update-image'], true)
    && (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true))) {
    respond(['ok' => false, 'error' => 'Only a director or manager can manage website content.'], 403);
}

try {
    $pdo = database();

    if ($action === 'save-timetable') {
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $grade = filter_var($input['grade'] ?? null, FILTER_VALIDATE_INT);
        $weekday = filter_var($input['weekday'] ?? null, FILTER_VALIDATE_INT);
        $period = filter_var($input['period'] ?? null, FILTER_VALIDATE_INT);
        $stream = input_text($input, 'stream', 1, false);
        $course = input_text($input, 'course', 120);
        $startsAt = input_text($input, 'starts_at', 5);
        $endsAt = input_text($input, 'ends_at', 5);
        $room = input_text($input, 'room', 80, false);
        $teacherId = filter_var($input['teacher_id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 0 || !$grade || !in_array($grade, [9, 10, 11, 12], true)
            || !in_array($weekday, [1, 2, 3, 4, 5, 6], true) || !in_array($period, range(1, 12), true)
            || !valid_school_course($grade, $stream, $course)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startsAt)
            || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $endsAt)
            || $startsAt >= $endsAt
            || (($input['teacher_id'] ?? '') !== '' && !$teacherId)) {
            respond(['ok' => false, 'error' => 'Check the class, course, period, time, room, and teacher.'], 422);
        }
        if ($teacherId) {
            $assignment = $pdo->prepare(
                "SELECT assignment.id FROM teacher_course_assignments assignment
                 JOIN staff_users teacher ON teacher.id = assignment.teacher_id AND teacher.role = 'teacher'
                 WHERE assignment.teacher_id = :teacher_id AND assignment.grade = :grade
                   AND assignment.stream = :stream AND assignment.course_name = :course LIMIT 1"
            );
            $assignment->execute([
                'teacher_id' => $teacherId,
                'grade' => $grade,
                'stream' => $stream,
                'course' => $course,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'Assign this teacher to the selected class and course first.'], 422);
            }
        }
        $classConflict = $pdo->prepare(
            'SELECT id FROM class_timetable
             WHERE grade = :grade AND stream = :stream AND weekday = :weekday AND id <> :excluded_id
               AND (period = :period OR (starts_at < :ends_at AND ends_at > :starts_at)) LIMIT 1'
        );
        $classConflict->execute([
            'grade' => $grade,
            'stream' => $stream,
            'weekday' => $weekday,
            'excluded_id' => $id,
            'period' => $period,
            'ends_at' => $endsAt,
            'starts_at' => $startsAt,
        ]);
        if ($classConflict->fetchColumn()) {
            respond(['ok' => false, 'error' => 'This class already has a lesson in that period or time range.'], 409);
        }
        if ($teacherId) {
            $teacherConflict = $pdo->prepare(
                'SELECT id FROM class_timetable
                 WHERE teacher_id = :teacher_id AND weekday = :weekday AND id <> :excluded_id
                   AND starts_at < :ends_at AND ends_at > :starts_at LIMIT 1'
            );
            $teacherConflict->execute([
                'teacher_id' => $teacherId,
                'weekday' => $weekday,
                'excluded_id' => $id,
                'ends_at' => $endsAt,
                'starts_at' => $startsAt,
            ]);
            if ($teacherConflict->fetchColumn()) {
                respond(['ok' => false, 'error' => 'This teacher already has a lesson during that time.'], 409);
            }
        }
        $values = [
            'grade' => $grade,
            'stream' => $stream,
            'weekday' => $weekday,
            'period' => $period,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'course_name' => $course,
            'room' => $room,
            'teacher_id' => $teacherId ?: null,
            'updated_by' => (int) $_SESSION['staff']['id'],
        ];
        if ($id > 0) {
            $update = $pdo->prepare(
                'UPDATE class_timetable
                 SET grade = :grade, stream = :stream, weekday = :weekday, period = :period,
                     starts_at = :starts_at, ends_at = :ends_at, course_name = :course_name,
                     room = :room, teacher_id = :teacher_id, updated_by = :updated_by
                 WHERE id = :id'
            );
            $update->execute($values + ['id' => $id]);
            if ($update->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM class_timetable WHERE id = :id');
                $exists->execute(['id' => $id]);
                if (!$exists->fetchColumn()) {
                    respond(['ok' => false, 'error' => 'That timetable entry no longer exists.'], 404);
                }
            }
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO class_timetable
                    (grade, stream, weekday, period, starts_at, ends_at, course_name, room, teacher_id, updated_by)
                 VALUES
                    (:grade, :stream, :weekday, :period, :starts_at, :ends_at, :course_name, :room, :teacher_id, :updated_by)'
            );
            $insert->execute($values);
        }
        respond(['ok' => true]);
    }

    if ($action === 'delete-timetable') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a timetable entry to remove.'], 422);
        }
        $delete = $pdo->prepare('DELETE FROM class_timetable WHERE id = :id');
        $delete->execute(['id' => $id]);
        if ($delete->rowCount() === 0) {
            respond(['ok' => false, 'error' => 'That timetable entry no longer exists.'], 404);
        }
        respond(['ok' => true]);
    }

    if ($action === 'save-homework') {
        $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT);
        $grade = filter_var($input['grade'] ?? null, FILTER_VALIDATE_INT);
        $stream = input_text($input, 'stream', 1, false);
        $course = input_text($input, 'course', 120);
        $title = input_text($input, 'title', 160);
        $instructions = input_text($input, 'instructions', 10000);
        $dueDate = input_text($input, 'due_date', 10, false);
        if ($id === false || $id < 0 || !$grade || !valid_school_course($grade, $stream, $course)
            || !valid_homework_due_date($dueDate)) {
            respond(['ok' => false, 'error' => 'Check the course and optional due date.'], 422);
        }
        $assignment = $pdo->prepare(
            'SELECT id FROM teacher_course_assignments
             WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream AND course_name = :course'
        );
        $assignment->execute([
            'teacher_id' => (int) $_SESSION['staff']['id'],
            'grade' => $grade,
            'stream' => $stream,
            'course' => $course,
        ]);
        if (!$assignment->fetchColumn()) {
            respond(['ok' => false, 'error' => 'You are not assigned to this class and course.'], 403);
        }
        if ($id > 0) {
            $update = $pdo->prepare(
                'UPDATE homework_assignments
                 SET grade = :grade, stream = :stream, course_name = :course_name,
                     title = :title, instructions = :instructions, due_date = :due_date
                 WHERE id = :id AND teacher_id = :teacher_id'
            );
            $update->execute([
                'id' => $id,
                'grade' => $grade,
                'stream' => $stream,
                'course_name' => $course,
                'title' => $title,
                'instructions' => $instructions,
                'due_date' => $dueDate !== '' ? $dueDate : null,
                'teacher_id' => (int) $_SESSION['staff']['id'],
            ]);
            if ($update->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM homework_assignments WHERE id = :id AND teacher_id = :teacher_id');
                $exists->execute(['id' => $id, 'teacher_id' => (int) $_SESSION['staff']['id']]);
                if (!$exists->fetchColumn()) {
                    respond(['ok' => false, 'error' => 'That assignment is not yours or no longer exists.'], 404);
                }
            }
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO homework_assignments
                    (teacher_id, grade, stream, course_name, title, instructions, due_date)
                 VALUES (:teacher_id, :grade, :stream, :course_name, :title, :instructions, :due_date)'
            );
            $insert->execute([
                'teacher_id' => (int) $_SESSION['staff']['id'],
                'grade' => $grade,
                'stream' => $stream,
                'course_name' => $course,
                'title' => $title,
                'instructions' => $instructions,
                'due_date' => $dueDate !== '' ? $dueDate : null,
            ]);
        }
        respond(['ok' => true]);
    }

    if ($action === 'delete-homework') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a homework assignment to remove.'], 422);
        }
        if (($_SESSION['staff']['role'] ?? '') === 'teacher') {
            $delete = $pdo->prepare('DELETE FROM homework_assignments WHERE id = :id AND teacher_id = :teacher_id');
            $delete->execute(['id' => $id, 'teacher_id' => (int) $_SESSION['staff']['id']]);
        } else {
            $delete = $pdo->prepare('DELETE FROM homework_assignments WHERE id = :id');
            $delete->execute(['id' => $id]);
        }
        if ($delete->rowCount() === 0) {
            respond(['ok' => false, 'error' => 'That homework assignment was not found or you cannot remove it.'], 404);
        }
        respond(['ok' => true]);
    }

    if ($action === 'submit-homework') {
        $homeworkId = filter_var($input['homework_id'] ?? null, FILTER_VALIDATE_INT);
        $responseText = input_text($input, 'response_text', 10000);
        if (!$homeworkId) {
            respond(['ok' => false, 'error' => 'Choose a homework assignment to submit.'], 422);
        }
        $assignment = $pdo->prepare(
            "SELECT homework.id, homework.due_date FROM homework_assignments homework
             JOIN student_accounts student ON student.id = :student_id AND student.status = :student_status
             JOIN admission_applications admission ON admission.id = student.application_id
             WHERE homework.id = :homework_id AND admission.status = :application_status
               AND homework.grade = admission.grade AND homework.stream = admission.stream"
        );
        $assignment->execute([
            'student_id' => (int) $_SESSION['student']['id'],
            'student_status' => 'active',
            'application_status' => 'approved',
            'homework_id' => $homeworkId,
        ]);
        $availableHomework = $assignment->fetch();
        if (!$availableHomework) {
            respond(['ok' => false, 'error' => 'That assignment is not available to your active class.'], 404);
        }
        if (is_string($availableHomework['due_date']) && $availableHomework['due_date'] < (new DateTimeImmutable('today'))->format('Y-m-d')) {
            respond(['ok' => false, 'error' => 'The due date has passed. Contact your teacher if you need to update this response.'], 409);
        }
        $submission = $pdo->prepare(
            'INSERT INTO homework_submissions (homework_id, student_account_id, response_text)
             VALUES (:homework_id, :student_id, :response_text)
             ON DUPLICATE KEY UPDATE response_text = VALUES(response_text), submitted_at = CURRENT_TIMESTAMP'
        );
        $submission->execute([
            'homework_id' => $homeworkId,
            'student_id' => (int) $_SESSION['student']['id'],
            'response_text' => $responseText,
        ]);
        respond(['ok' => true]);
    }

    if ($action === 'assign-course') {
        $teacherId = filter_var($input['teacher_id'] ?? null, FILTER_VALIDATE_INT);
        $grade = filter_var($input['grade'] ?? null, FILTER_VALIDATE_INT);
        $stream = input_text($input, 'stream', 1, false);
        $course = input_text($input, 'course', 120);
        if (!$teacherId || !$grade || !valid_school_course($grade, $stream, $course)) {
            respond(['ok' => false, 'error' => 'Choose a valid teacher, class, stream, and course.'], 422);
        }
        $teacher = $pdo->prepare("SELECT id FROM staff_users WHERE id = :id AND role = 'teacher'");
        $teacher->execute(['id' => $teacherId]);
        if (!$teacher->fetchColumn()) {
            respond(['ok' => false, 'error' => 'That teacher account does not exist.'], 404);
        }
        $insert = $pdo->prepare(
            'INSERT INTO teacher_course_assignments (teacher_id, grade, stream, course_name, assigned_by)
             VALUES (:teacher_id, :grade, :stream, :course_name, :assigned_by)
             ON DUPLICATE KEY UPDATE assigned_by = VALUES(assigned_by)'
        );
        $insert->execute([
            'teacher_id' => $teacherId,
            'grade' => $grade,
            'stream' => $stream,
            'course_name' => $course,
            'assigned_by' => (int) $_SESSION['staff']['id'],
        ]);
        respond(['ok' => true]);
    }

    if ($action === 'remove-course-assignment') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a course assignment to remove.'], 422);
        }
        $delete = $pdo->prepare('DELETE FROM teacher_course_assignments WHERE id = :id');
        $delete->execute(['id' => $id]);
        if ($delete->rowCount() === 0) {
            respond(['ok' => false, 'error' => 'That course assignment no longer exists.'], 404);
        }
        respond(['ok' => true]);
    }

    if ($action === 'save-attendance') {
        $grade = filter_var($input['grade'] ?? null, FILTER_VALIDATE_INT);
        $stream = input_text($input, 'stream', 1, false);
        $date = input_text($input, 'date', 10);
        $records = $input['records'] ?? null;
        if (!$grade || !in_array($grade, [9, 10, 11, 12], true)
            || !valid_school_course($grade, $stream, school_subjects($grade, $stream)[0] ?? '')
            || !valid_attendance_date($date) || !is_array($records) || count($records) === 0 || count($records) > 500) {
            respond(['ok' => false, 'error' => 'Choose a valid class and date and include its student attendance.'], 422);
        }
        if (($_SESSION['staff']['role'] ?? '') === 'teacher') {
            $assignment = $pdo->prepare(
                'SELECT id FROM teacher_course_assignments
                 WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream LIMIT 1'
            );
            $assignment->execute([
                'teacher_id' => (int) $_SESSION['staff']['id'],
                'grade' => $grade,
                'stream' => $stream,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'You are not assigned to record attendance for this class.'], 403);
            }
        }
        $normalized = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                respond(['ok' => false, 'error' => 'The submitted attendance list is invalid.'], 422);
            }
            $studentId = filter_var($record['student_id'] ?? null, FILTER_VALIDATE_INT);
            $status = $record['status'] ?? null;
            $note = $record['note'] ?? '';
            if (!$studentId || isset($normalized[$studentId])
                || !is_string($status) || !in_array($status, ['present', 'absent', 'late', 'excused'], true)
                || !is_string($note) || mb_strlen($note) > 250) {
                respond(['ok' => false, 'error' => 'Check each student’s attendance status and note.'], 422);
            }
            $normalized[$studentId] = ['status' => $status, 'note' => trim($note)];
        }
        $pdo->beginTransaction();
        try {
            $rosterQuery = $pdo->prepare(
                "SELECT student.id FROM student_accounts student
                 JOIN admission_applications admission ON admission.id = student.application_id
                 WHERE student.status = :student_status AND admission.status = :application_status
                   AND admission.grade = :grade AND admission.stream = :stream
                 ORDER BY student.id"
            );
            $rosterQuery->execute([
                'student_status' => 'active',
                'application_status' => 'approved',
                'grade' => $grade,
                'stream' => $stream,
            ]);
            $roster = array_map('intval', $rosterQuery->fetchAll(PDO::FETCH_COLUMN));
            $submittedRoster = array_map('intval', array_keys($normalized));
            sort($roster);
            sort($submittedRoster);
            if ($roster !== $submittedRoster || !$roster) {
                $pdo->rollBack();
                respond(['ok' => false, 'error' => 'The class list changed. Reload the attendance register before saving.'], 409);
            }
            $save = $pdo->prepare(
                'INSERT INTO student_attendance
                    (student_account_id, attendance_date, status, note, marked_by)
                 VALUES (:student_id, :attendance_date, :status, :note, :marked_by)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), note = VALUES(note), marked_by = VALUES(marked_by)'
            );
            foreach ($normalized as $studentId => $record) {
                $save->execute([
                    'student_id' => $studentId,
                    'attendance_date' => $date,
                    'status' => $record['status'],
                    'note' => $record['note'],
                    'marked_by' => (int) $_SESSION['staff']['id'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        respond(['ok' => true, 'saved_count' => count($normalized)]);
    }

    if ($action === 'save-result') {
        $studentAccountId = filter_var($input['student_account_id'] ?? null, FILTER_VALIDATE_INT);
        $academicYear = input_text($input, 'academic_year', 20);
        $semester = filter_var($input['semester'] ?? null, FILTER_VALIDATE_INT);
        $course = input_text($input, 'course', 120);
        if (!$studentAccountId || !in_array($semester, [1, 2], true)
            || !preg_match('/^[0-9]{4}([ -]?[A-Za-z.]{1,6})?$/', $academicYear)) {
            respond(['ok' => false, 'error' => 'Check the selected student, academic year, and semester.'], 422);
        }
        $scores = [
            'test_score' => score_input($input, 'test_score', 10),
            'assignment_score' => score_input($input, 'assignment_score', 10),
            'mid_exam_score' => score_input($input, 'mid_exam_score', 30),
            'final_exam_score' => score_input($input, 'final_exam_score', 50),
        ];
        $studentQuery = $pdo->prepare(
            "SELECT s.id, a.grade, a.stream FROM student_accounts s
             JOIN admission_applications a ON a.id = s.application_id
             WHERE s.id = :id AND s.status = 'active' AND a.status = 'approved'"
        );
        $studentQuery->execute(['id' => $studentAccountId]);
        $student = $studentQuery->fetch();
        if (!$student) {
            respond(['ok' => false, 'error' => 'That active student account was not found.'], 404);
        }
        if (!valid_school_course((int) $student['grade'], $student['stream'], $course)) {
            respond(['ok' => false, 'error' => 'That course is not part of this student’s grade and stream.'], 422);
        }
        if (($_SESSION['staff']['role'] ?? '') === 'teacher') {
            $assignment = $pdo->prepare(
                'SELECT id FROM teacher_course_assignments
                 WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream AND course_name = :course'
            );
            $assignment->execute([
                'teacher_id' => (int) $_SESSION['staff']['id'],
                'grade' => (int) $student['grade'],
                'stream' => $student['stream'],
                'course' => $course,
            ]);
            if (!$assignment->fetchColumn()) {
                respond(['ok' => false, 'error' => 'You are not assigned to teach this student’s course.'], 403);
            }
        }
        $insert = $pdo->prepare(
            "INSERT INTO student_results
                (student_account_id, academic_year, semester, course_name, test_score,
                 assignment_score, mid_exam_score, final_exam_score, status, updated_by,
                 submitted_by, submitted_at, reviewed_by, reviewed_at, review_note)
             VALUES
                (:student_account_id, :academic_year, :semester, :course_name, :test_score,
                 :assignment_score, :mid_exam_score, :final_exam_score, 'draft', :updated_by,
                 NULL, NULL, NULL, NULL, '')
             ON DUPLICATE KEY UPDATE
                test_score = VALUES(test_score), assignment_score = VALUES(assignment_score),
                mid_exam_score = VALUES(mid_exam_score), final_exam_score = VALUES(final_exam_score),
                status = 'draft', updated_by = VALUES(updated_by), published_by = NULL, published_at = NULL,
                submitted_by = NULL, submitted_at = NULL, reviewed_by = NULL, reviewed_at = NULL, review_note = ''"
        );
        $insert->execute(array_merge($scores, [
            'student_account_id' => $studentAccountId,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'course_name' => $course,
            'updated_by' => (int) $_SESSION['staff']['id'],
        ]));
        $lookup = $pdo->prepare(
            'SELECT id, status FROM student_results
             WHERE student_account_id = :student_account_id AND academic_year = :academic_year
               AND semester = :semester AND course_name = :course_name'
        );
        $lookup->execute([
            'student_account_id' => $studentAccountId,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'course_name' => $course,
        ]);
        respond(['ok' => true, 'result' => $lookup->fetch()]);
    }

    if ($action === 'submit-result') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a saved result to submit.'], 422);
        }
        $resultQuery = $pdo->prepare(
            'SELECT r.status, r.course_name, a.grade, a.stream
             FROM student_results r
             JOIN student_accounts s ON s.id = r.student_account_id
             JOIN admission_applications a ON a.id = s.application_id
             WHERE r.id = :id AND s.status = :student_status AND a.status = :application_status'
        );
        $resultQuery->execute(['id' => $id, 'student_status' => 'active', 'application_status' => 'approved']);
        $result = $resultQuery->fetch();
        if (!$result) {
            respond(['ok' => false, 'error' => 'That student result no longer exists.'], 404);
        }
        $assignment = $pdo->prepare(
            'SELECT id FROM teacher_course_assignments
             WHERE teacher_id = :teacher_id AND grade = :grade AND stream = :stream AND course_name = :course'
        );
        $assignment->execute([
            'teacher_id' => (int) $_SESSION['staff']['id'],
            'grade' => (int) $result['grade'],
            'stream' => $result['stream'],
            'course' => $result['course_name'],
        ]);
        if (!$assignment->fetchColumn()) {
            respond(['ok' => false, 'error' => 'You are not assigned to submit this class and course.'], 403);
        }
        if (!in_array($result['status'], ['draft', 'revision_requested'], true)) {
            respond(['ok' => false, 'error' => 'Only a saved draft or requested revision can be submitted.'], 409);
        }
        $submit = $pdo->prepare(
            "UPDATE student_results
             SET status = 'submitted', submitted_by = :submitted_by, submitted_at = CURRENT_TIMESTAMP,
                 reviewed_by = NULL, reviewed_at = NULL
             WHERE id = :id AND status IN ('draft', 'revision_requested')"
        );
        $submit->execute(['submitted_by' => (int) $_SESSION['staff']['id'], 'id' => $id]);
        if ($submit->rowCount() === 0) {
            $currentStatus = $pdo->prepare('SELECT status FROM student_results WHERE id = :id');
            $currentStatus->execute(['id' => $id]);
            $status = $currentStatus->fetchColumn();
            if (!is_string($status)) {
                respond(['ok' => false, 'error' => 'That student result no longer exists.'], 404);
            }
            if ($status !== 'submitted') {
                respond(['ok' => false, 'error' => 'That result has changed. Reload the gradebook and try again.'], 409);
            }
        }
        respond(['ok' => true]);
    }

    if ($action === 'publish-result') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a result to publish.'], 422);
        }
        $publish = $pdo->prepare(
            "UPDATE student_results
             SET status = 'published', published_by = :published_by, published_at = CURRENT_TIMESTAMP,
                 reviewed_by = :reviewed_by, reviewed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status IN ('draft', 'submitted')"
        );
        $publish->execute([
            'published_by' => (int) $_SESSION['staff']['id'],
            'reviewed_by' => (int) $_SESSION['staff']['id'],
            'id' => $id,
        ]);
        if ($publish->rowCount() === 0) {
            $check = $pdo->prepare('SELECT status FROM student_results WHERE id = :id');
            $check->execute(['id' => $id]);
            $currentStatus = $check->fetchColumn();
            if (!is_string($currentStatus)) {
                respond(['ok' => false, 'error' => 'That result no longer exists.'], 404);
            }
            if ($currentStatus !== 'published') {
                respond(['ok' => false, 'error' => 'That result could not be published.'], 409);
            }
        }
        respond(['ok' => true]);
    }

    if ($action === 'request-result-revision') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        $note = input_text($input, 'note', 500);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose a submitted result to return.'], 422);
        }
        $review = $pdo->prepare(
            "UPDATE student_results
             SET status = 'revision_requested', review_note = :note,
                 reviewed_by = :reviewed_by, reviewed_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = 'submitted'"
        );
        $review->execute(['note' => $note, 'reviewed_by' => (int) $_SESSION['staff']['id'], 'id' => $id]);
        if ($review->rowCount() === 0) {
            $check = $pdo->prepare('SELECT status FROM student_results WHERE id = :id');
            $check->execute(['id' => $id]);
            $currentStatus = $check->fetchColumn();
            if (!is_string($currentStatus)) {
                respond(['ok' => false, 'error' => 'That result no longer exists.'], 404);
            }
            respond(['ok' => false, 'error' => 'Only a submitted result can be returned for changes.'], 409);
        }
        respond(['ok' => true]);
    }

    if ($action === 'student-login') {
        $studentId = strtoupper(input_text($input, 'student_id', 24));
        $password = $input['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            respond(['ok' => false, 'error' => 'Enter your student ID and password.'], 422);
        }
        $statement = $pdo->prepare(
            "SELECT id, student_id, full_name, password_hash
             FROM student_accounts WHERE student_id = :student_id AND status = 'active' LIMIT 1"
        );
        $statement->execute(['student_id' => $studentId]);
        $student = $statement->fetch();
        if (!$student || !password_verify($password, $student['password_hash'])) {
            respond(['ok' => false, 'error' => 'Sign-in failed. Check your student ID and password.'], 401);
        }
        session_regenerate_id(true);
        unset($_SESSION['staff']);
        $_SESSION['student'] = [
            'id' => (int) $student['id'],
            'student_id' => $student['student_id'],
            'name' => $student['full_name'],
        ];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        respond(['ok' => true]);
    }

    if ($action === 'change-password') {
        $currentPassword = $input['current_password'] ?? null;
        $newPassword = $input['new_password'] ?? null;
        $confirmPassword = $input['confirm_password'] ?? null;
        if (!is_string($currentPassword) || !is_string($newPassword) || !is_string($confirmPassword)
            || $currentPassword === '' || mb_strlen($newPassword) < 12 || strlen($newPassword) > 72
            || $newPassword !== $confirmPassword) {
            respond(['ok' => false, 'error' => 'Use a matching new password of at least 12 characters (maximum 72 bytes).'], 422);
        }

        if (isset($_SESSION['staff']['id'])) {
            $id = (int) $_SESSION['staff']['id'];
            $lookup = $pdo->prepare('SELECT password_hash FROM staff_users WHERE id = :id');
            $lookup->execute(['id' => $id]);
            $passwordHash = $lookup->fetchColumn();
            if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
                respond(['ok' => false, 'error' => 'Your current password is incorrect.'], 403);
            }
            if (password_verify($newPassword, $passwordHash)) {
                respond(['ok' => false, 'error' => 'Choose a new password different from your current password.'], 422);
            }
            $update = $pdo->prepare('UPDATE staff_users SET password_hash = :password_hash WHERE id = :id');
            $update->execute(['password_hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $id]);
        } elseif (isset($_SESSION['student']['id'])) {
            $id = (int) $_SESSION['student']['id'];
            $lookup = $pdo->prepare(
                "SELECT password_hash FROM student_accounts WHERE id = :id AND status = 'active'"
            );
            $lookup->execute(['id' => $id]);
            $passwordHash = $lookup->fetchColumn();
            if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
                respond(['ok' => false, 'error' => 'Your current password is incorrect or your account is inactive.'], 403);
            }
            if (password_verify($newPassword, $passwordHash)) {
                respond(['ok' => false, 'error' => 'Choose a new password different from your current password.'], 422);
            }
            $update = $pdo->prepare('UPDATE student_accounts SET password_hash = :password_hash WHERE id = :id');
            $update->execute(['password_hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $id]);
        } else {
            respond(['ok' => false, 'error' => 'Sign in before changing your password.'], 401);
        }

        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        respond(['ok' => true]);
    }

    if (in_array($action, ['create-teacher', 'create-staff'], true)) {
        if (!isset($_SESSION['staff']) || !in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true)) {
            respond(['ok' => false, 'error' => 'Only a director or manager can create staff accounts.'], 403);
        }
        $name = input_text($input, 'name', 120);
        $username = strtolower(input_text($input, 'username', 40));
        $role = $action === 'create-teacher' ? 'teacher' : input_text($input, 'role', 40);
        $password = $input['password'] ?? null;
        if (!in_array($role, ['director', 'manager', 'registrar', 'teacher', 'school_supervisor', 'education_office_chief'], true)
            || !preg_match('/^[a-z0-9._-]{3,40}$/', $username)
            || !is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72) {
            respond(['ok' => false, 'error' => 'Choose an allowed staff role, a valid username, and a temporary password of 12–72 characters.'], 422);
        }
        if (in_array($role, ['director', 'manager'], true)
            && ($_SESSION['staff']['role'] ?? '') !== 'director') {
            respond(['ok' => false, 'error' => 'Only a director can create director or manager accounts.'], 403);
        }
        $insert = $pdo->prepare(
            "INSERT INTO staff_users (username, password_hash, full_name, role)
             VALUES (:username, :password_hash, :full_name, :role)"
        );
        try {
            $insert->execute([
                'username' => $username,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'full_name' => $name,
                'role' => $role,
            ]);
        } catch (PDOException $error) {
            if ($error->getCode() === '23000') {
                respond(['ok' => false, 'error' => 'That username is already in use. Choose another.'], 409);
            }
            throw $error;
        }
        respond(['ok' => true]);
    }

    if ($action === 'contact') {
        $name = input_text($input, 'name', 120);
        $phone = input_text($input, 'phone', 40, false);
        $message = input_text($input, 'message', 4000);
        $statement = $pdo->prepare(
            'INSERT INTO contact_messages (name, phone, message) VALUES (:name, :phone, :message)'
        );
        $statement->execute(['name' => $name, 'phone' => $phone, 'message' => $message]);
        respond(['ok' => true]);
    }

    if ($action === 'save-content') {
        if (!in_array($_SESSION['staff']['role'] ?? '', ['director', 'manager'], true)) {
            respond(['ok' => false, 'error' => 'Only a director or manager can edit website content.'], 403);
        }
        $content = $input['content'] ?? null;
        $validationError = validate_site_content($content, default_site_content());
        if ($validationError !== null) {
            respond(['ok' => false, 'error' => $validationError], 422);
        }
        $contentJson = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($contentJson)) {
            respond(['ok' => false, 'error' => 'Website content could not be encoded.'], 422);
        }
        $statement = $pdo->prepare(
            'INSERT INTO site_content (id, content_json, updated_by)
             VALUES (1, :content_json, :updated_by)
             ON DUPLICATE KEY UPDATE content_json = VALUES(content_json), updated_by = VALUES(updated_by)'
        );
        $statement->execute([
            'content_json' => $contentJson,
            'updated_by' => (int) $_SESSION['staff']['id'],
        ]);
        respond(['ok' => true]);
    }

    if ($action === 'delete-image') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose an image to delete.'], 422);
        }
        $statement = $pdo->prepare('SELECT filename FROM site_media WHERE id = :id');
        $statement->execute(['id' => $id]);
        $filename = $statement->fetchColumn();
        if (!is_string($filename)) {
            respond(['ok' => false, 'error' => 'That image was already removed.'], 404);
        }
        $delete = $pdo->prepare('DELETE FROM site_media WHERE id = :id');
        $delete->execute(['id' => $id]);
        $path = __DIR__ . '/uploads/images/' . basename($filename);
        if (is_file($path) && !@unlink($path)) {
            error_log('Hanna SRS could not remove image file: ' . basename($filename));
            respond(['ok' => false, 'error' => 'The image record was deleted, but its file could not be removed. Check folder permissions.'], 500);
        }
        respond(['ok' => true]);
    }

    if ($action === 'update-image') {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            respond(['ok' => false, 'error' => 'Choose an image to update.'], 422);
        }
        $title = input_text($input, 'title', 120);
        $alt = input_text($input, 'alt_text', 180, false);
        $statement = $pdo->prepare(
            'UPDATE site_media SET title = :title, alt_text = :alt_text WHERE id = :id'
        );
        $statement->execute(['title' => $title, 'alt_text' => $alt, 'id' => $id]);
        if ($statement->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT id FROM site_media WHERE id = :id');
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) {
                respond(['ok' => false, 'error' => 'That image was already removed.'], 404);
            }
        }
        respond(['ok' => true]);
    }

    if ($action === 'admission') {
        $first = input_text($input, 'first', 80);
        $father = input_text($input, 'father', 80);
        $grandfather = input_text($input, 'grandfather', 80);
        $sex = input_text($input, 'sex', 1);
        $birthDate = input_text($input, 'birth_date', 40);
        $region = input_text($input, 'region', 80);
        $zone = input_text($input, 'zone', 80);
        $woreda = input_text($input, 'woreda', 100, false);
        $grade = filter_var($input['grade'] ?? null, FILTER_VALIDATE_INT);
        $stream = input_text($input, 'stream', 1, false);
        $previousSchool = input_text($input, 'previous_school', 160, false);
        $guardian = input_text($input, 'guardian', 160);
        $phone = input_text($input, 'phone', 40);

        if (!in_array($sex, ['M', 'F'], true) || !in_array($grade, [9, 10, 11, 12], true)
            || ($grade >= 11 && !in_array($stream, ['N', 'S'], true))) {
            respond(['ok' => false, 'error' => 'Please check the selected grade, stream, and sex.'], 422);
        }
        if ($grade < 11) {
            $stream = '';
        }

        $reference = 'HSS-' . strtoupper(bin2hex(random_bytes(4)));
        $statement = $pdo->prepare(
            'INSERT INTO admission_applications
                (reference, first_name, father_name, grandfather_name, sex, birth_date_ec,
                 region, zone, woreda, grade, stream, previous_school, guardian_name, guardian_phone)
             VALUES
                (:reference, :first_name, :father_name, :grandfather_name, :sex, :birth_date_ec,
                 :region, :zone, :woreda, :grade, :stream, :previous_school, :guardian_name, :guardian_phone)'
        );
        $statement->execute([
            'reference' => $reference,
            'first_name' => $first,
            'father_name' => $father,
            'grandfather_name' => $grandfather,
            'sex' => $sex,
            'birth_date_ec' => $birthDate,
            'region' => $region,
            'zone' => $zone,
            'woreda' => $woreda,
            'grade' => $grade,
            'stream' => $stream,
            'previous_school' => $previousSchool,
            'guardian_name' => $guardian,
            'guardian_phone' => $phone,
        ]);
        respond(['ok' => true, 'reference' => $reference], 201);
    }

    respond(['ok' => false, 'error' => 'Unknown request.'], 404);
} catch (Throwable $error) {
    error_log('Hanna SRS API error: ' . $error->getMessage());
    respond(['ok' => false, 'error' => 'The school server could not save your request. Please try again later.'], 503);
}
