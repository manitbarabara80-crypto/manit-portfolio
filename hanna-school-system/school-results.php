<?php
declare(strict_types=1);

function submitted_result_reports(PDO $pdo): array
{
    $statement = $pdo->query(
        "SELECT a.grade, a.stream, r.course_name, r.academic_year, r.semester,
                COUNT(*) AS submitted_count, MAX(r.submitted_at) AS latest_submission,
                GROUP_CONCAT(DISTINCT teacher.full_name ORDER BY teacher.full_name SEPARATOR ', ') AS teachers
         FROM student_results r
         JOIN student_accounts s ON s.id = r.student_account_id AND s.status = 'active'
         JOIN admission_applications a ON a.id = s.application_id AND a.status = 'approved'
         LEFT JOIN staff_users teacher ON teacher.id = r.submitted_by
         WHERE r.status = 'submitted'
         GROUP BY a.grade, a.stream, r.course_name, r.academic_year, r.semester
         ORDER BY r.academic_year DESC, r.semester, a.grade, a.stream, r.course_name"
    );
    return $statement->fetchAll();
}
