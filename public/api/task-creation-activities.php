<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/auth.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    $userId = (int)(current_user_id() ?? 0);
    $targetId = filter_input(INPUT_GET, 'target_id', FILTER_VALIDATE_INT) ?: 0;
    $objectiveId = filter_input(INPUT_GET, 'objective_id', FILTER_VALIDATE_INT) ?: 0;

    if ($userId < 1 || $targetId < 1 || $objectiveId < 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Select an objective and target first.', 'activities' => []]);
        exit;
    }

    $deptStmt = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id = u.employee_id WHERE u.id = ? LIMIT 1');
    $deptStmt->execute([$userId]);
    $departmentId = (int)($deptStmt->fetchColumn() ?: 0);
    if ($departmentId < 1) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Your user account is not linked to a department.', 'activities' => []]);
        exit;
    }

    $fyStmt = $pdo->query("SELECT fy.id FROM financial_years fy JOIN activity_statuses fs ON fs.id = fy.is_active AND fs.status = 'Active' ORDER BY fy.id DESC LIMIT 1");
    $activeFinancialYearId = (int)($fyStmt->fetchColumn() ?: 0);
    if ($activeFinancialYearId < 1) {
        echo json_encode(['success' => true, 'message' => 'No active financial year is configured.', 'activities' => []]);
        exit;
    }

    // Confirm that the target belongs to this user's department, the selected objective,
    // and the currently active financial year before returning any activity names.
    $targetCheck = $pdo->prepare("SELECT t.id
        FROM tasksmis_targets t
        JOIN tasksmis_objectives o ON o.id = t.objective_id
        JOIN financial_years fy ON fy.id = o.financial_year
        JOIN activity_statuses ts ON ts.id = t.is_active AND ts.status = 'Active'
        JOIN activity_statuses os ON os.id = o.is_active AND os.status = 'Active'
        JOIN activity_statuses fs ON fs.id = fy.is_active AND fs.status = 'Active'
        WHERE t.id = ? AND t.objective_id = ? AND t.department_id = ? AND fy.id = ?
        LIMIT 1");
    $targetCheck->execute([$targetId, $objectiveId, $departmentId, $activeFinancialYearId]);
    if (!$targetCheck->fetchColumn()) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'The selected target does not belong to this objective, department, or active financial year.', 'activities' => []]);
        exit;
    }

    $activityStmt = $pdo->prepare("SELECT a.id, a.activity_code, a.activity_name
        FROM tasksmis_activities a
        JOIN tasksmis_targets t ON t.id = a.target_id
        JOIN tasksmis_objectives o ON o.id = a.objective_id
        JOIN financial_years fy ON fy.id = o.financial_year
        JOIN activity_statuses ast ON ast.id = a.is_active AND ast.status = 'Active'
        JOIN activity_statuses ts ON ts.id = t.is_active AND ts.status = 'Active'
        JOIN activity_statuses os ON os.id = o.is_active AND os.status = 'Active'
        JOIN activity_statuses fs ON fs.id = fy.is_active AND fs.status = 'Active'
        WHERE a.target_id = ? AND a.objective_id = ? AND t.department_id = ? AND fy.id = ?
        ORDER BY a.activity_code, a.id");
    $activityStmt->execute([$targetId, $objectiveId, $departmentId, $activeFinancialYearId]);
    $activities = array_map(static function (array $row): array {
        return [
            'id' => (int)$row['id'],
            'label' => trim((string)$row['activity_code']) . ' — ' . trim((string)$row['activity_name']),
        ];
    }, $activityStmt->fetchAll());

    echo json_encode([
        'success' => true,
        'message' => $activities ? '' : 'No active activities are registered for this target.',
        'activities' => $activities,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('Task creation activity lookup failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Activities could not be loaded. Please try again or contact the system administrator.', 'activities' => []]);
}
