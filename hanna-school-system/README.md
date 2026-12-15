# Hanna Secondary School — XAMPP package

This package connects the public admission and contact forms to MySQL and provides role-based staff and student pages. Director and manager accounts can edit public text, announcements, social links, uploaded images, and staff accounts.

## Install on XAMPP

1. Copy this folder into `C:\xampp\htdocs\hanna-srs-xampp`.
2. Start **Apache** and **MySQL** in the XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin` and import `schema.sql`. Re-importing the updated schema on an existing installation adds result review, attendance, timetable, homework, individual homepage-slide images, and oversight staff roles without deleting existing records.
4. Copy `database.example.php` to `database.php.local`. Edit the MySQL username/password there if your XAMPP installation differs from its default `root` account with a blank password.
   The Apache rules block direct web requests for this local configuration and the SQL schema file.
5. Open `http://localhost/hanna-srs-xampp/setup.php` and create the first director, manager, or registrar account. Choose a unique password of at least 12 characters. Setup locks itself after this account is created.
6. Open `http://localhost/hanna-srs-xampp/`.
7. Sign in at `http://localhost/hanna-srs-xampp/admin.php` using the director or manager account.
   The student sign-in is on the home page; after admission approval, students can also open `http://localhost/hanna-srs-xampp/portal.php` after signing in.
   To reveal the owner sign-in shortcut from the public home page, click the school logo five times quickly. The shortcut is hidden from regular visitors, but access is still protected by the Director/Manager sign-in; hiding the link is not a substitute for authentication.
8. Use **Website manager** to edit the school identity, home slides and highlights, school description, services, academics, admissions, calendar, staff, FAQs, announcements, contact details, and official Facebook, Instagram, Telegram, YouTube, TikTok, and X links. For each editable text, enter English and its Amharic translation in the paired fields; the public language button selects which saved text visitors see. Blank translations use the built-in Amharic text where available and otherwise keep the English value with a notice. Social links must use HTTPS and the matching platform domain. Leave a link blank until the school confirms the official account.
9. In **School images and gallery**, upload a JPEG, PNG, or WebP up to 5 MB. Replace the logo, shared homepage fallback, or any of up to eight homepage slides individually; gallery photos can be added, replaced, recaptioned, and deleted. The upload directory rejects executable file types.
10. Use **Staff accounts** to create and assign Director, Manager, Registrar, Teacher, School Supervisor, and Education Office Chief accounts. Only a Director can create another Director or Manager. Give each person their username and temporary password privately; they can change their password after signing in.
11. When a registrar, director, or manager approves an admission, the staff page creates a student account and displays its student ID and temporary password once. Share those credentials privately; the student can sign in on the school website and change their password.

## Publish on free PHP/MySQL hosting

The public website uses PHP and MySQL for its content, admissions, contact form, and student portal. A static host such as GitHub Pages or a standard Vercel static deployment cannot run this backend. One free-hosting option that currently advertises PHP and MySQL is [InfinityFree](https://www.infinityfree.com/); check its current plan limits and terms before signing up.

1. Create a hosting account and a free subdomain in the provider's control panel.
2. Create a MySQL database there and note its exact host, database name, username, and password. Do not send these credentials in chat.
3. Upload the project files to the host's document root (often named `htdocs`). Keep your local `database.php.local` private. In the host's file manager, copy `database.example.php` to `database.php.local` and replace all connection values with the provider's database details. Do not use XAMPP's `root` user or a blank database password on the public server.
4. Import `schema.sql` into the new database using the hosting provider's phpMyAdmin.
5. Enable the provider's HTTPS certificate, then open `https://YOUR-SUBDOMAIN/setup.php` and create the first director account. The setup page locks after the first account is created.
6. Test the public homepage, contact form, admission form, staff sign-in, and image uploads. Confirm `uploads/images` is writable by PHP and remove any sample accounts or records before launch.

Free hosting is suitable for a public demo, not automatically safe for real student records. Do not upload student names, admission documents, or grades unless the school approves the provider and its privacy/security terms. A live site URL is only created after the owner sets up the hosting account and uploads the files.

## Role access

- **Director and Manager:** manage the school website, staff accounts, admissions, courses, results, attendance, timetable, and homework oversight.
- **Registrar:** review admissions and contact messages and activate student accounts.
- **Teacher:** work with assigned classes and courses, submit results for review, record attendance, and manage course homework.
- **Student:** view their own published results and attendance and work with their assigned homework.
- **School Supervisor and Education Office Chief:** view read-only, school-level aggregate counts and enrollment by grade; they cannot access student names, IDs, contacts, or individual marks. This installation reports only this school, not multiple schools.

The site must be opened through Apache (`http://localhost/...`), not by double-clicking `index.html`; PHP and database requests do not run from a `file://` page.

## Current scope

The admission applications and contact messages are validated on the server and stored in MySQL. Director, manager, and registrar accounts can review applications and messages. Director and manager accounts can edit public website content, images, and teacher accounts. Teachers, managers, directors, registrars, and admitted students can change their own passwords after signing in; each change verifies the current password and saves a password hash.

Registrar, director, and manager accounts review admissions and public enquiries. Directors and managers manage website content, staff accounts, course assignments, result publication, class timetables, and homework oversight. Timetable entries validate class/teacher conflicts and require teachers to be assigned to that course. Assigned teachers enter or update test (10), assignment (10), mid-exam (30), and final (50) marks as drafts, then submit results to the director. Directors and managers can review grouped class reports, approve and publish results, or return an individual result with written feedback. Teachers can correct and resubmit returned marks. Directors and managers can export a loaded course report as CSV. Assigned teachers also record daily attendance for every student in their classes; director/manager attendance reports include present, absent, late, excused, and attendance rates, and can be exported to CSV. Assigned teachers create or update course homework and review student responses; directors and managers can review submissions and remove assignments. Students can review their own attendance history, published timetable, homework instructions, submit or update a written response before the due date, see only published results, filter results by academic year and semester, change their password, and print a report card.

The current course catalog is configured in `school-academics.php` for Grades 9–10 general secondary and Grades 11–12 Natural Science / Social Science streams. Confirm the school’s subjects and 10/10/30/50 assessment weights against the current approved Ethiopian and regional curriculum before using this for official records; this software does not certify curriculum compliance. Online fee payments and semester registration are not yet available as workflows.

For a public deployment, configure a non-empty database password and HTTPS, restrict access to the staff admin page, and remove local QA accounts and sample results before using real student data. Back up the database and `uploads/images` before making significant changes.
