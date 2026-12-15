<?php
declare(strict_types=1);

function school_subjects(int $grade, string $stream): array
{
    if ($grade === 9 || $grade === 10) {
        return [
            'Amharic', 'English', 'Mathematics', 'Physics', 'Chemistry',
            'Biology', 'Civics', 'History', 'Geography', 'ICT', 'HPE',
        ];
    }

    if (($grade === 11 || $grade === 12) && $stream === 'N') {
        return ['English', 'Mathematics', 'Physics', 'Chemistry', 'Biology', 'ICT', 'Entrepreneurship'];
    }

    if (($grade === 11 || $grade === 12) && $stream === 'S') {
        return ['English', 'Mathematics', 'History', 'Geography', 'Economics', 'Business', 'ICT'];
    }

    return [];
}

function school_course_catalog(): array
{
    return [
        ['grade' => 9, 'stream' => '', 'label' => 'Grade 9', 'courses' => school_subjects(9, '')],
        ['grade' => 10, 'stream' => '', 'label' => 'Grade 10', 'courses' => school_subjects(10, '')],
        ['grade' => 11, 'stream' => 'N', 'label' => 'Grade 11 · Natural Science', 'courses' => school_subjects(11, 'N')],
        ['grade' => 11, 'stream' => 'S', 'label' => 'Grade 11 · Social Science', 'courses' => school_subjects(11, 'S')],
        ['grade' => 12, 'stream' => 'N', 'label' => 'Grade 12 · Natural Science', 'courses' => school_subjects(12, 'N')],
        ['grade' => 12, 'stream' => 'S', 'label' => 'Grade 12 · Social Science', 'courses' => school_subjects(12, 'S')],
    ];
}

function valid_school_course(int $grade, string $stream, string $course): bool
{
    return in_array($course, school_subjects($grade, $stream), true);
}
