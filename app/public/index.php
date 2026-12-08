<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/config.php';
require_once $root . '/src/Logger.php';
Logger::registerHandlers();

require_once $root . '/src/Database.php';
require_once $root . '/src/Helpers.php';
require_once $root . '/src/Csrf.php';
require_once $root . '/src/Grades.php';
require_once $root . '/src/Audit.php';
require_once $root . '/src/Auth.php';
require_once $root . '/src/Sso.php';
require_once $root . '/src/GradebookRepo.php';
require_once $root . '/src/Layout.php';
require_once $root . '/src/Controllers/AuthController.php';
require_once $root . '/src/Controllers/FacultyController.php';
require_once $root . '/src/Controllers/StudentController.php';
require_once $root . '/src/Controllers/AdminController.php';

Auth::startSession();

try {
    $pdo = Database::pdo();
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = rtrim($path, '/') ?: '/';

    switch ($path) {
        case '/':
            $user = Auth::user($pdo);
            if ($user === null) {
                Helpers::redirect('/login');
            }
            if ((int)$user['must_change_password'] === 1) {
                Helpers::redirect('/change-password');
            }
            Helpers::redirect(Auth::homePath($user['role']));

        case '/api/health':
        case '/api/health.php':
            $pdo->query('SELECT 1');
            Helpers::jsonResponse(['ok' => true, 'module' => 'gradebook']);
            break;
        case '/sso':
        case '/sso.php':
            $token = trim((string)($_GET['token'] ?? ''));
            $verified = $token !== '' ? Sso::verifyWithSis($token) : null;
            if ($verified === null) {
                Helpers::flash('error', 'Single sign-on link is invalid or expired. Please sign in normally.');
                Helpers::redirect('/login');
            }
            $ssoUser = Sso::loginFromVerified($pdo, $verified);
            if ($ssoUser === null) {
                Helpers::flash('error', 'Account is inactive or unavailable. Please sign in normally.');
                Helpers::redirect('/login');
            }
            Helpers::flash('success', 'Signed in via SIS as ' . Auth::fullName($ssoUser) . '.');
            Helpers::redirect(Auth::homePath($ssoUser['role']));
            break;

        case '/login':
            AuthController::showLogin($pdo);
            break;
        case '/logout':
            AuthController::logout();
            break;
        case '/change-password':
            AuthController::changePassword($pdo);
            break;

        // Faculty routes
        case '/faculty/classes':
            FacultyController::myClasses($pdo);
            break;
        case '/faculty/class-record':
            FacultyController::classRecord($pdo);
            break;
        case '/api/faculty/score':
            FacultyController::saveScoreApi($pdo);
            break;
        case '/api/faculty/cell-history':
            FacultyController::cellHistoryApi($pdo);
            break;
        case '/faculty/assessment/create':
            FacultyController::createAssessment($pdo);
            break;
        case '/faculty/assessment/update':
            FacultyController::updateAssessment($pdo);
            break;
        case '/faculty/assessment/delete':
            FacultyController::deleteAssessment($pdo);
            break;
        case '/faculty/student-status':
            FacultyController::saveStudentStatus($pdo);
            break;
        case '/faculty/period/submit':
            FacultyController::submitPeriod($pdo);
            break;
        case '/faculty/export-csv':
            FacultyController::exportCsv($pdo);
            break;
        case '/faculty/print':
            FacultyController::printView($pdo);
            break;
        case '/faculty/setup':
            FacultyController::setup($pdo);
            break;
        case '/faculty/history':
            FacultyController::history($pdo);
            break;

        // Student routes
        case '/student/grades':
            StudentController::myGrades($pdo);
            break;
        case '/student/subject':
            StudentController::subjectDetail($pdo);
            break;

        // Admin routes
        case '/admin/terms':
            AdminController::terms($pdo);
            break;
        case '/admin/terms/create':
            AdminController::createTerm($pdo);
            break;
        case '/admin/terms/activate':
            AdminController::activateTerm($pdo);
            break;
        case '/admin/terms/periods':
            AdminController::savePeriods($pdo);
            break;
        case '/admin/scale':
            AdminController::scale($pdo);
            break;
        case '/admin/scale/save':
            AdminController::saveScale($pdo);
            break;
        case '/admin/users':
            AdminController::users($pdo);
            break;
        case '/admin/users/create':
            AdminController::createUser($pdo);
            break;
        case '/admin/users/toggle':
            AdminController::toggleUser($pdo);
            break;
        case '/admin/users/reset-password':
            AdminController::resetPassword($pdo);
            break;
        case '/admin/users/delete':
            AdminController::deleteUser($pdo);
            break;
        case '/admin/sections':
            AdminController::sections($pdo);
            break;
        case '/admin/sections/save':
            AdminController::saveSection($pdo);
            break;
        case '/admin/sections/unlock-setup':
            AdminController::unlockSetup($pdo);
            break;
        case '/admin/class-list':
            AdminController::classList($pdo);
            break;
        case '/admin/class-list/add':
            AdminController::addStudentToClass($pdo);
            break;
        case '/admin/class-list/remove':
            AdminController::removeStudentFromClass($pdo);
            break;
        case '/admin/class-list/csv-preview':
            AdminController::previewCsv($pdo);
            break;
        case '/admin/class-list/csv-commit':
            AdminController::commitCsv($pdo);
            break;
        case '/admin/class-list/csv-discard':
            AdminController::discardCsv($pdo);
            break;
        case '/admin/submissions':
            AdminController::submissions($pdo);
            break;
        case '/admin/submissions/unlock':
            AdminController::unlockPeriod($pdo);
            break;
        case '/admin/audit':
            AdminController::auditLog($pdo);
            break;

        default:
            http_response_code(404);
            if (Helpers::isJsonRequest()) {
                Helpers::jsonResponse(['error' => 'Endpoint not found.'], 404);
            }
            $user = Auth::user($pdo);
            Layout::renderError('Page Not Found', 'The requested page does not exist.', $user);
            break;
    }
} catch (Throwable $e) {
    Logger::error('Unhandled exception', [
        'message' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
    if (Helpers::isJsonRequest()) {
        Helpers::jsonResponse(['error' => 'An unexpected error occurred. Check the application log for details.'], 500);
    }
    http_response_code(500);
    Layout::renderError('Something went wrong', 'An unexpected server error occurred. The details have been logged for the administrator.');
}
