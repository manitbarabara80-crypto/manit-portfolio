<?php
declare(strict_types=1);

function valid_attendance_date(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$parsed || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $parsed->format('Y-m-d') !== $date) {
        return false;
    }
    $today = new DateTimeImmutable('today');
    return $parsed <= $today && $parsed >= $today->modify('-365 days');
}

function valid_homework_due_date(string $date): bool
{
    if ($date === '') {
        return true;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$parsed || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        || $parsed->format('Y-m-d') !== $date) {
        return false;
    }
    $today = new DateTimeImmutable('today');
    return $parsed >= $today->modify('-30 days') && $parsed <= $today->modify('+366 days');
}

function attendance_class_report(PDO $pdo, string $from, string $to): array
{
    $statement = $pdo->prepare(
        'SELECT attendance.attendance_date, admissions.grade, admissions.stream,
                COUNT(*) AS marked_count,
                SUM(attendance.status = :present_status) AS present_count,
                SUM(attendance.status = :absent_status) AS absent_count,
                SUM(attendance.status = :late_status) AS late_count,
                SUM(attendance.status = :excused_status) AS excused_count,
                GROUP_CONCAT(DISTINCT teachers.full_name ORDER BY teachers.full_name SEPARATOR \', \') AS teachers
         FROM student_attendance attendance
         JOIN student_accounts students ON students.id = attendance.student_account_id
         JOIN admission_applications admissions ON admissions.id = students.application_id
         LEFT JOIN staff_users teachers ON teachers.id = attendance.marked_by
         WHERE attendance.attendance_date BETWEEN :from_date AND :to_date
           AND students.status = :student_status AND admissions.status = :application_status
         GROUP BY attendance.attendance_date, admissions.grade, admissions.stream
         ORDER BY attendance.attendance_date DESC, admissions.grade, admissions.stream'
    );
    $statement->execute([
        'present_status' => 'present',
        'absent_status' => 'absent',
        'late_status' => 'late',
        'excused_status' => 'excused',
        'from_date' => $from,
        'to_date' => $to,
        'student_status' => 'active',
        'application_status' => 'approved',
    ]);
    return $statement->fetchAll();
}
