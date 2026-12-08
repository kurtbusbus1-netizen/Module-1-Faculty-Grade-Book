# Grade Book: Faculty Class Record (Module 1) - Build Spec

Goal: a Grade Book that real faculty, students and the registrar can use for one school term.
Only Grade Book features. Do not build enrollment, scheduling, payments, messaging, announcements,
LMS file submissions, project management or anything from other SIS modules.

## Stack and place
- Plain PHP 8.2 + MySQL/MariaDB (XAMPP), PDO with prepared statements only. No framework, no Composer,
  no build step, so classmates can maintain it. Vanilla JS. One shared CSS file.
- Folder: `app` (do not touch the classmate's original Grade Book).
- Database: `gradebook_v2`. Files: `database/schema.sql`, `database/seed.sql`, `database/install.php` (creates DB, runs both).
- Config: `config.php` (DB creds, `DEMO_MODE`, school name, timezone `Asia/Manila`).
- Run: `C:\xampp\php\php.exe -S localhost:8092 -t public public/router.php`. `start.bat` starts it and opens the browser.
- Only `public/` is web-served. Everything else (config, src, database, logs) sits outside it.

## Roles (server-side checks on every request, never trust the page)
1. **Admin (Registrar)**: sets up the term and grading rules, assigns faculty, manages class lists, sees all grade sheets, unlocks submitted grades.
2. **Faculty**: sees and edits ONLY their own class sections.
3. **Student**: sees ONLY their own grades, read-only.

## Grading model (Philippine college)
- **Term** (e.g. AY 2026-2027, 1st Semester) has **grading periods** with weights that sum to 100. Default: Prelim 30, Midterm 30, Finals 40. One active term.
- **Class section** = subject code + subject name + units + section (e.g. BSIT-2A) + term + assigned faculty.
- **Grading components** per class section, same for every period: name + weight, must sum to exactly 100.
  Default template (faculty can edit before any score is entered): Quizzes 20, Activities/Lab 25, Major Exam 40, Attendance 10, Recitation 5.
- **Assessment** = created once per class: title (unique per period + component), component, period, max score (> 0), date.
- **Score cell** per student per assessment, one of:
  - a number from 0 to max score, up to 2 decimals;
  - blank = missing (counts as 0 in the grade, shown amber, counted in a "missing" badge);
  - `EX` = excused (left out of the computation for that student).
- **Component %** = sum(scores) / sum(max scores) x 100, over that student's non-excused assessments in that component and period. A component with no assessments yet is left out and the remaining weights are scaled up; the grid shows "Weights used: 60 of 100" in that case.
- **Period grade %** = sum(component weight x component %) / weights used. Round to 2 decimals only at display and at final.
- **Final grade %** = sum(period weight x period grade %). Only periods that are submitted count toward the official final; the student view shows "Final grade available after Finals is submitted".
- **Equivalent** (transmutation table, editable by admin, these are the defaults):
  97-100 = 1.00, 94-96.99 = 1.25, 91-93.99 = 1.50, 88-90.99 = 1.75, 85-87.99 = 2.00,
  82-84.99 = 2.25, 79-81.99 = 2.50, 76-78.99 = 2.75, 75-75.99 = 3.00, below 75 = 5.00. Passing = 75.
- **Remarks**: Passed / Failed from the equivalent. Faculty may set INC (incomplete) or DRP (dropped) for a student, with a required note; INC/DRP show instead of the number.
- Put all math in ONE file `src/Grades.php` with pure functions, and test it in `tests/grades_test.php` (plain PHP asserts, run with `php tests/grades_test.php`, prints PASS/FAIL per case). Cases: normal, all-EX component, blanks as 0, missing component scaling, boundary values 74.99 / 75.00 / 96.99 / 97.00, INC/DRP override, rounding.

## Submission and locking
- Faculty clicks **Submit Prelim grades** (etc.). Confirm dialog in the page (not `confirm()`), listing missing-score count and INC count first.
- Submitted period = locked: no score, assessment or component edits for that period. The grid shows a lock banner with who/when.
- Admin can **Unlock** a period for a class with a required reason. Faculty sees the reason.
- Components and weights lock once any score exists (faculty must ask admin to unlock the class setup).

## Audit trail (grade disputes)
- Every score create/change/clear, EX, INC/DRP, submission and unlock writes to `audit_log` (who, role, class, student, assessment, old, new, reason, time).
- Faculty: "Change history" per class. Admin: full log with filters (class, faculty, date). Clicking a cell's history icon shows that cell's changes.

## Pages
### Login
- Student number or email + password. `password_hash`/`password_verify`. Session regenerate on login. Lock out after 5 failed tries for 15 minutes (per account and per IP).
- New accounts made by admin get a random temporary password shown ONCE to the admin, and must change it at first login.
- When `DEMO_MODE` is true, show a small "Demo accounts" box with the seeded logins. False hides it.

### Faculty
1. **My Classes**: cards per class section of the active term: subject code + name, section, students count, per-period status chips (Not started / In progress / Submitted), missing scores count. Nothing from other faculty.
2. **Class Record** (the main screen, must feel like a real paper class record turned digital):
   - Header: subject, section, term, faculty, period tabs (Prelim / Midterm / Finals / Summary).
   - Grid: students as rows (sorted by last name, show student no.), assessments as columns grouped under component headers that show the weight. Under each assessment title: max score and date.
   - Sticky header row and sticky first column. Horizontal scroll inside the grid only.
   - Type directly in cells. Enter = down, Tab = right, Shift+Tab = left, arrow keys move. Typing `ex` sets EX. Saves on blur/move with a small "Saved" / "Saving..." / "Error, not saved" status; failed saves stay visible and retry.
   - Invalid input (above max, negative, text) turns red with a message and is NOT saved.
   - Right side computed columns: each component %, Period grade %, Equivalent, Remarks, Missing count. Failed rows get a subtle red marker, INC/DRP shown as chips.
   - Buttons: **Add assessment** (modal: title, component, max score, date), edit/delete assessment (delete asks to type the title if scores exist), **Set INC/DRP** per student (modal with note), **Submit period**, **Export CSV**, **Print class record**.
   - Footer row: class average per assessment and per computed column.
3. **Summary tab**: per student: Prelim %, Midterm %, Finals %, Final %, Equivalent, Remarks. Class stats: average, passed, failed, INC, DRP counts. Grade distribution as a simple bar row (1.00 ... 5.00 counts).
4. **Grading setup** (per class): components and weights with live total ("Total: 100 / 100"), Save disabled unless exactly 100. Read-only when locked.
5. **Print class record**: print-friendly page (school name, subject, section, term, faculty, table of students x assessments for the chosen period OR the summary, computed grades, "Prepared by: ____ Faculty" and "Received by: ____ Registrar" lines). Uses `@media print`, no buttons printed.
6. **Change history** for the class.

### Student
1. **My Grades**: one card per enrolled subject for the active term: subject, faculty, each period's grade % + equivalent (only for SUBMITTED periods; others show "Not yet released"), final grade and remark when Finals is submitted.
2. **Subject detail**: their own scores per assessment for submitted periods only (score / max, EX shown as "Excused", missing shown as "No score"). Never other students' data. No class ranking.
- Works well at 375-400px wide (cards, no wide tables needed).

### Admin (Registrar)
1. **Term & periods**: create term, set active term, period names/weights (sum 100).
2. **Grading scale**: edit the transmutation table and passing mark, with validation (no gaps or overlaps, covers 0-100).
3. **Users**: list/search faculty and students, create, deactivate, reset password (temp password shown once). Cannot delete a user who has grades; deactivate instead.
4. **Class sections**: create/edit (subject code, name, units, section, term, faculty).
5. **Class list**: add/remove students to a class section; **Import CSV** (student_no, last_name, first_name, email) with a preview step showing new/existing/invalid rows before saving. Removing a student who has scores asks for confirmation and keeps the scores in the audit log.
6. **Grade submissions**: table of every class x period with status, submitted by/at, Unlock button (reason required), View (read-only class record).
7. **Audit log** with filters.

## Security must-haves
- CSRF token on every POST. Session cookie HttpOnly + SameSite=Lax. Escape every output (`htmlspecialchars`). Prepared statements only.
- Every endpoint checks role AND ownership (faculty owns the class section; student is enrolled and only their own rows). Test by changing ids in requests.
- No stack traces or SQL errors shown to users; log them to `logs/app.log`.
- Score values validated server-side too (0..max, 2 decimals, or EX/blank). Locked periods rejected server-side.

## Look and feel
- Same family as the classmate's Grade Book: maroon `#850018`, dark maroon gradient header, gold accent `#ffd21a`, warm white background. Light mode default, dark mode toggle remembered.
- Clean, calm, readable: system font stack or "Manrope"/Inter from Google Fonts with fallback. 14-15px base, generous spacing, rounded 10-12px cards, soft shadows. Numbers in tabular figures, right-aligned.
- Clear empty states ("No assessments yet. Add the first one."), loading states, and friendly error messages. No raw JSON or PHP errors on screen.
- Accessible: labels on all inputs, visible focus ring, color is never the only signal (icons/text for missing/failed/locked), contrast AA.
- No emojis in the UI.

## Seed data (demo)
- Term AY 2026-2027 1st Semester (active), Prelim 30 / Midterm 30 / Finals 40.
- Admin: `registrar@demo.edu` / `Admin@12345`.
- Faculty: `prof.cruz@demo.edu` / `Faculty@12345` (IT201 Data Structures BSIT-2A, IT202 Object-Oriented Programming BSIT-2B), `prof.santos@demo.edu` / `Faculty@12345` (IT203 Database Systems BSIT-2A).
- 24 students (12 in BSIT-2A, 12 in BSIT-2B), student numbers 2026-00001 to 2026-00024, password `Student@12345`, Filipino names. Demo accounts do not force a password change.
- Each class: Prelim fully scored AND submitted (locked); Midterm in progress (some assessments, a few blanks, one EX); Finals empty.
- Include: one clearly failing student, one high achiever, one INC with note, one EX case.

## Done means
- `php tests/grades_test.php` all PASS.
- Every page works for every role with the seed data, no console errors, no PHP warnings in the log.
- A faculty member can run a full period with only the keyboard: add 3 assessments, type 12 scores each, see grades update, submit.
- README.md: how to install (XAMPP, `php database/install.php`), run, demo logins, the grading formula in plain words, and how to turn DEMO_MODE off.
