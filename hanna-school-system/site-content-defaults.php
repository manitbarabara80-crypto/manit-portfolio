<?php
declare(strict_types=1);

function default_site_content(): array
{
    return [
        'identity' => [
            'name' => 'Hanna Secondary School',
            'region' => 'South Ethiopia Regional State · Education Bureau',
            'motto' => 'Quality education for every student.',
            'directorName' => 'School Administration',
            'directorMessage' => 'Welcome to Hanna Secondary School. We work with teachers, parents and the community so that every student learns, grows and is ready for the future.',
            'footerDescription' => 'General secondary education, Grades 9–12. South Ethiopia Regional State.',
        ],
        'home' => [
            'slides' => [
                ['title' => 'Hanna Secondary School', 'description' => 'Quality education for every student in Salamago Woreda, South Omo Zone, Grades 9–12.'],
                ['title' => 'Learning that prepares you for tomorrow', 'description' => 'Grades 9–12 with Natural Science and Social Science streams, taught by dedicated teachers.'],
                ['title' => 'Admissions are open', 'description' => 'Apply online from home. The registrar will contact you after checking your documents.'],
                ['title' => 'Student account access', 'description' => 'Admitted students can view published course results, print their report card, and change their password.'],
            ],
            'stats' => [
                ['value' => '9–12', 'label' => 'Grades'],
                ['value' => '2', 'label' => 'Semesters'],
                ['value' => 'N / S', 'label' => 'Upper-grade streams'],
                ['value' => 'Online', 'label' => 'Admissions'],
            ],
        ],
        'about' => [
            'title' => 'About Us',
            'intro' => 'Hanna Secondary School is a general secondary school in Salamago Woreda, South Omo Zone, South Ethiopia Regional State. We teach Grades 9–12 under the Ethiopian national curriculum.',
            'missionTitle' => 'Our mission',
            'mission' => 'To give every student a strong academic foundation, good character and the skills to succeed in the national examination, in higher education and at work.',
            'visionTitle' => 'Our vision',
            'vision' => 'A school in South Ethiopia known for quality teaching, disciplined learners and a close partnership with families and the community.',
            'valuesTitle' => 'Our values',
            'values' => 'Integrity, respect, hard work, equality of boys and girls, and care for the community and the environment.',
            'directorTitle' => 'Message from the Director',
        ],
        'services' => [
            'title' => 'Our Services',
            'lead' => 'Everything a student and family needs, online and at the school office.',
            'items' => [
                ['icon' => '📝', 'title' => 'Online admission', 'description' => 'Apply from home. The registrar reviews your application and contacts your guardian.'],
                ['icon' => '🎓', 'title' => 'Student account access', 'description' => 'Admitted students can securely sign in, view published course results, and change their password.'],
                ['icon' => '📊', 'title' => 'Results and report cards', 'description' => 'Students can review published marks by course and semester and print a report card.'],
                ['icon' => '🗓️', 'title' => 'Attendance', 'description' => 'Teachers record class attendance; admitted students can securely review their attendance history.'],
                ['icon' => '📅', 'title' => 'Class timetable', 'description' => 'The school publishes weekly class schedules for students and assigned teachers.'],
                ['icon' => '📚', 'title' => 'Course homework', 'description' => 'Teachers post assignments and students submit written responses through their accounts.'],
                ['icon' => '💳', 'title' => 'Fees in Birr', 'description' => 'For tuition balances and payments, contact the school finance office.'],
                ['icon' => '📢', 'title' => 'Notices', 'description' => 'Current exam dates and school events will be posted here.'],
            ],
        ],
        'academics' => [
            'title' => 'Academics',
            'lead' => 'Two semesters each year. Every subject is marked out of 100, and students need 50% to pass.',
            'courses' => [
                ['title' => 'Grades 9–10 · General Secondary', 'subjects' => 'Amharic, English, Mathematics, Physics, Chemistry, Biology, Civics, History, Geography, ICT, HPE.'],
                ['title' => 'Grades 11–12 · Natural Science', 'subjects' => 'English, Mathematics, Physics, Chemistry, Biology, ICT, Entrepreneurship.'],
                ['title' => 'Grades 11–12 · Social Science', 'subjects' => 'English, Mathematics, History, Geography, Economics, Business, ICT.'],
                ['title' => 'Student life', 'subjects' => 'Girls’ club, mind club, science club, civics and ethics club, environmental club and sports. Grade 12 students are prepared for the national university entrance examination.'],
            ],
        ],
        'admissions' => [
            'title' => 'Admissions',
            'lead' => 'Apply online in a few minutes. The registrar replies after checking your documents.',
            'stepsTitle' => 'How to join',
            'steps' => [
                'Fill in the online application form.',
                'The registrar reviews your application and documents.',
                'The school contacts your guardian about the decision and next steps.',
                'Bring the required documents to the school office when requested.',
            ],
            'documentsTitle' => 'Documents to bring',
            'documents' => [
                'Previous grade card or Grade 8 certificate',
                'Birth certificate or kebele ID',
                'Transfer letter (for students from other schools)',
                'Two passport photos',
            ],
        ],
        'calendar' => [
            'title' => 'Academic Calendar',
            'lead' => 'The two semesters and the public holidays. Exam dates are announced in the notices below.',
            'events' => [
                ['date' => 'Meskerem 1', 'event' => 'Enkutatash – Ethiopian New Year'],
                ['date' => 'Meskerem 17', 'event' => 'Meskel'],
                ['date' => 'Tahsas 29', 'event' => 'Genna – Ethiopian Christmas'],
                ['date' => 'Tir 11', 'event' => 'Timkat'],
                ['date' => 'Yekatit 23', 'event' => 'Victory of Adwa'],
                ['date' => 'Miyazia 23', 'event' => 'International Labour Day'],
                ['date' => 'Miyazia 27', 'event' => 'Patriots’ Victory Day'],
                ['date' => 'Meskerem – Tir', 'event' => 'Semester I'],
                ['date' => 'Yekatit – Sene', 'event' => 'Semester II'],
            ],
        ],
        'staff' => [
            'title' => 'Our Staff',
            'lead' => 'Our school team is here to support students and families.',
            'people' => [
                ['name' => 'School Administration', 'role' => 'School office'],
            ],
        ],
        'gallery' => [
            'title' => 'School Gallery',
            'lead' => 'A look at our campus, classrooms, library, laboratories, sports and school events.',
        ],
        'faq' => [
            'title' => 'Frequently Asked Questions',
            'items' => [
                ['question' => 'How do I apply for admission?', 'answer' => 'Press “Apply Now”, fill in the form and submit it. Keep your reference number. The registrar will review your application and contact your guardian.'],
                ['question' => 'How are marks calculated?', 'answer' => 'Each subject is marked out of 100: test 10, assignment 10, mid-exam 30 and final exam 50. A student needs an average of 50% to be promoted.'],
                ['question' => 'How can students see their results?', 'answer' => 'Admitted students can sign in with their student ID to view results published by the school for each course and semester. Contact the registrar for account or result questions.'],
                ['question' => 'I forgot my password. What should I do?', 'answer' => 'Contact the registrar’s office to reset your account password.'],
                ['question' => 'Which streams are available in Grades 11 and 12?', 'answer' => 'Natural Science and Social Science. Grades 9 and 10 follow the general secondary curriculum.'],
            ],
        ],
        'news' => [
            'title' => 'News & Announcements',
            'lead' => 'Exam dates, registration deadlines and school events.',
            'items' => [
                ['title' => 'Welcome to our school website', 'date' => '', 'description' => 'The school office will share official announcements here.'],
            ],
        ],
        'contact' => [
            'title' => 'Contact Us',
            'lead' => 'Use the contact form below to reach the school office.',
            'officeTitle' => 'School office',
            'address' => 'Salamago Woreda, South Omo Zone, South Ethiopia Regional State, Ethiopia',
            'phone' => '',
            'email' => '',
            'hours' => '',
            'socialLinks' => [
                'facebook' => '',
                'instagram' => '',
                'telegram' => '',
                'youtube' => '',
                'tiktok' => '',
                'x' => '',
            ],
        ],
        'translations' => [
            'am' => [],
        ],
    ];
}

function normalize_site_content(array $content): array
{
    $defaults = default_site_content();
    if (isset($content['contact']) && is_array($content['contact'])
        && !array_key_exists('socialLinks', $content['contact'])) {
        $content['contact']['socialLinks'] = $defaults['contact']['socialLinks'];
    }
    if (!array_key_exists('translations', $content)) {
        $content['translations'] = $defaults['translations'];
    }
    return $content;
}

function site_content_is_list(array $value): bool
{
    return $value === [] || array_keys($value) === range(0, count($value) - 1);
}

function validate_site_content(mixed $value, mixed $template, string $path = 'content'): ?string
{
    if ($path === 'content') {
        if (!is_array($value) || !is_array($template)) {
            return $path . ' has an invalid structure.';
        }
        $translations = $value['translations'] ?? null;
        $content = $value;
        $contentTemplate = $template;
        unset($content['translations'], $contentTemplate['translations']);
        if (array_keys($content) !== array_keys($contentTemplate)) {
            return 'content has missing or unexpected fields.';
        }
        foreach ($contentTemplate as $key => $childTemplate) {
            if (($error = validate_site_content($content[$key], $childTemplate, 'content.' . $key)) !== null) {
                return $error;
            }
        }
        if (!is_array($translations) || array_keys($translations) !== ['am']) {
            return 'content.translations must contain Amharic translations.';
        }
        return validate_site_content_translation_map($translations['am'], $content);
    }

    if (is_string($template)) {
        if (!is_string($value) || mb_strlen($value) > 2000) {
            return $path . ' must be text with at most 2,000 characters.';
        }
        $socialPathPrefix = str_starts_with($path, 'content.contact.socialLinks.')
            ? 'content.contact.socialLinks.'
            : (str_starts_with($path, 'content.data.contact.socialLinks.') ? 'content.data.contact.socialLinks.' : null);
        if ($socialPathPrefix !== null) {
            if ($value === '') {
                return null;
            }

            if (mb_strlen($value) > 500 || filter_var($value, FILTER_VALIDATE_URL) === false) {
                return $path . ' must be a valid social-media URL or blank.';
            }
            $parts = parse_url($value);
            $allowedHosts = [
                'facebook' => ['facebook.com', 'fb.com', 'fb.me'],
                'instagram' => ['instagram.com'],
                'telegram' => ['t.me', 'telegram.me'],
                'youtube' => ['youtube.com', 'youtu.be'],
                'tiktok' => ['tiktok.com'],
                'x' => ['x.com', 'twitter.com'],
            ];
            $platform = substr($path, strlen($socialPathPrefix));
            $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
            $isAllowedHost = false;
            foreach ($allowedHosts[$platform] ?? [] as $allowedHost) {
                if ($host === $allowedHost || str_ends_with($host, '.' . $allowedHost)) {
                    $isAllowedHost = true;
                    break;
                }
            }
            if (($parts['scheme'] ?? '') !== 'https' || !$isAllowedHost
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                return $path . ' must use an HTTPS link from its matching social platform.';
            }
        }
        return null;
    }

    if (!is_array($template) || !is_array($value)) {
        return $path . ' has an invalid structure.';
    }

    if (site_content_is_list($template)) {
        $maxItems = $path === 'content.home.slides' ? 8 : 50;
        if (!site_content_is_list($value) || count($value) > $maxItems) {
            return $path . ' has too many entries.';
        }
        $sample = $template[0] ?? null;
        if ($sample !== null && $value === [] && $path !== 'content.news.items') {
            return $path . ' must contain at least one entry.';
        }
        if ($sample === null && $value !== [] && $path === 'content.news.items') {
            $sample = ['title' => '', 'date' => '', 'description' => ''];
        }
        if ($sample === null && $value !== []) {
            return $path . ' does not accept new entries.';
        }
        foreach ($value as $index => $item) {
            if (($error = validate_site_content($item, $sample, $path . '[' . $index . ']')) !== null) {
                return $error;
            }
        }
        return null;
    }

    if (array_keys($value) !== array_keys($template)) {
        return $path . ' has missing or unexpected fields.';
    }
    foreach ($template as $key => $childTemplate) {
        if (($error = validate_site_content($value[$key], $childTemplate, $path . '.' . $key)) !== null) {
            return $error;
        }
    }
    return null;
}

function validate_site_content_translation_map(mixed $translations, array $content): ?string
{
    if (!is_array($translations) || count($translations) > 1000) {
        return 'content.translations.am must be a text map with at most 1,000 entries.';
    }
    foreach ($translations as $path => $translation) {
        if (!is_string($path) || $path === '' || mb_strlen($path) > 200
            || !is_string($translation) || mb_strlen($translation) > 2000
            || !site_content_translation_path_exists($content, $path)) {
            return 'content.translations.am contains an invalid text field.';
        }
    }
    return null;
}

function site_content_translation_path_exists(array $content, string $path): bool
{
    if (str_starts_with($path, 'contact.socialLinks.')) {
        return false;
    }
    $current = $content;
    foreach (explode('.', $path) as $part) {
        if (!is_array($current)) {
            return false;
        }
        if (site_content_is_list($current)) {
            if (!ctype_digit($part) || !array_key_exists((int) $part, $current)) {
                return false;
            }
            $current = $current[(int) $part];
        } else {
            if (!array_key_exists($part, $current)) {
                return false;
            }
            $current = $current[$part];
        }
    }
    return is_string($current);
}
