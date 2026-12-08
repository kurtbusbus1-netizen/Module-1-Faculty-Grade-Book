# Grade Book: Faculty Class Record (Module 1) — Portable Edition

A self-contained PHP 8.2 + MariaDB Faculty Class Record web application for Registrars (Admin), Faculty, and Students following the Philippine college grading workflow. No XAMPP, PHP, or MySQL installation is required on your PC.

## How to Run
1. Extract the `.zip` archive completely (`Extract All...`) — do not launch from inside the compressed folder.
2. Double-click **`START.bat`** in the `Module 1 - Faculty Grade Book` folder.
   - Starts the bundled MariaDB (`127.0.0.1:3407`) and PHP web server (`127.0.0.1:8092` or next free port) cleanly in the background using the pre-seeded database in `runtime\data\`.
   - Opens your default browser to the login page automatically.
3. When finished, double-click **`STOP.bat`** to cleanly shut down only this folder's portable servers.

> Advanced: `app\database\install.php` resets/re-seeds `gradebook_v2` against `127.0.0.1:3407`, and `runtime\php\php.exe -n -d extension_dir=runtime\php\ext -d extension=php_pdo_mysql.dll -d extension=php_mbstring.dll app\tests\grades_test.php` runs the 20 grading engine unit tests.

## Demo Logins (`DEMO_MODE = true`)
- **Admin (Registrar)**: `registrar@demo.edu` / `Admin@12345`
- **Faculty**:
  - `prof.cruz@demo.edu` / `Faculty@12345` (`IT201` Data Structures BSIT-2A, `IT202` Object-Oriented Programming BSIT-2B)
  - `prof.santos@demo.edu` / `Faculty@12345` (`IT203` Database Systems BSIT-2A)
- **Students**: `2026-00001` through `2026-00024` (or their `@demo.edu` email) / `Student@12345`

## Grading Formula (Plain Explanation)
1. **Assessments & Score Cells**: Each assessment belongs to one grading component (default: Quizzes 20%, Activities/Lab 25%, Major Exam 40%, Attendance 10%, Recitation 5%) and one period (default: Prelim 30%, Midterm 30%, Finals 40%).
   - A numeric score (`0` to `max_score`) counts normally.
   - A **blank** cell counts as `0` in the component total and increments the student's missing-score badge.
   - **`EX` (Excused)** leaves that assessment out of both the numerator and denominator for that student.
2. **Component %**: `sum(student's non-excused scores) / sum(non-excused max scores) * 100`.
3. **Period Grade %**: `sum(component weight * component %) / weights used`. Components with no assessments yet (or where all assessments are `EX` for that student) are excluded and the remaining weights scale up automatically.
4. **Rounding & Transmutation**: Intermediate values stay unrounded; totals are rounded to 2 decimal places only for display and final transmutation (`97-100 = 1.00`, ..., `75-75.99 = 3.00`, `< 75 = 5.00`).
5. **Final Grade %**: Weighted average across **submitted** periods only. Students see released period grades only after the period is submitted, and see the official final grade after Finals is submitted. Faculty may also mark a student `INC` or `DRP` with a required note.

## Turning `DEMO_MODE` Off for Production
1. Open `app\config.php` and change:
   ```php
   define('DEMO_MODE', false);
   ```
   This hides the Demo Accounts disclosure on the login screen.
2. Update `DB_USER` / `DB_PASS` in `app\config.php` if using non-default credentials and change or deactivate the seeded demo accounts.
