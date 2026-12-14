<?php
require_once __DIR__ . '/../includes/auth.php'; require_login();

$title='Tickets';
$errors=[];
if (!user_can('view_ticket')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canCreateTicket = user_can('create_ticket');

if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='create_ticket') {
    verify_csrf();
    if (!$canCreateTicket) { http_response_code(403); exit('You do not have permission to create tickets.'); }
    $requester=hd_requester_scope() ? hd_my_employee_id() : (int)($_POST['requester_id']??0);   // a Normal User can only raise tickets for himself/herself
    $category=(int)($_POST['category_id']??0);
    $priority=trim($_POST['priority']??'');
    $preferred=trim($_POST['preferred_contact_method']??'');
    $subject=trim($_POST['subject']??'');
    $description=trim($_POST['description']??'');

    if ($requester<1) $errors[]='Please select a requester.';
    if ($category<1) $errors[]='Please select a category.';
    if (!in_array($priority,['Low','Medium','High','Critical'],true)) $errors[]='Please select a valid priority.';
    if ($preferred!=='') { $pc=$pdo->prepare('SELECT 1 FROM hd_preferred_contact_methods WHERE preferred_contact=? AND is_active=1 LIMIT 1'); $pc->execute([$preferred]); if (!$pc->fetchColumn()) $errors[]='Please select a valid contact method.'; }
    if ($subject==='') $errors[]='Subject is required.';
    if ($description==='') $errors[]='Description is required.';

    $attachment = $_FILES['attachment'] ?? null;
    $maxUploadBytes = 5 * 1024 * 1024;
    $allowedMimes = ['application/pdf','image/jpeg','image/png','image/gif','text/plain','text/csv','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/vnd.ms-excel','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    if ($attachment && ($attachment['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($attachment['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) $errors[] = (($attachment['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($attachment['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE) ? 'Attachment exceeds the maximum allowed size of 5 MB.' : 'The attachment could not be uploaded.';
        elseif ((int)($attachment['size'] ?? 0) > $maxUploadBytes) $errors[] = 'Attachment exceeds the maximum allowed size of 5 MB.';
        elseif (!is_uploaded_file($attachment['tmp_name'] ?? '')) $errors[] = 'Invalid attachment upload.';
        else { $finfo = new finfo(FILEINFO_MIME_TYPE); $detectedMime = $finfo->file($attachment['tmp_name']); if (!in_array($detectedMime, $allowedMimes, true)) $errors[] = 'Unsupported attachment type. Upload PDF, image, Word, Excel, CSV or text files only.'; }
    }

    if (!$errors) {
        $check=$pdo->prepare("SELECT id FROM employees WHERE id=? LIMIT 1"); $check->execute([$requester]);
        if (!$check->fetchColumn()) $errors[]='Selected requester was not found.';
        $check=$pdo->prepare("SELECT id FROM hd_ticket_categories WHERE id=? AND is_active=1 LIMIT 1"); $check->execute([$category]);
        if (!$check->fetchColumn()) $errors[]='Selected category was not found.';
    }

    if (!$errors) {
        $storedAttachmentPath = null;
        try {
            $pdo->beginTransaction();
            $num=ticket_number($pdo);
            $stmt=$pdo->prepare("INSERT INTO hd_tickets(ticket_number,requester_id,category_id,subject,description,priority,status,preferred_contact_method) VALUES(?,?,?,?,?,?,?,?)");
            $stmt->execute([$num,$requester,$category,$subject,$description,$priority,'Open',$preferred?:null]);
            $id=(int)$pdo->lastInsertId();
            $storedAttachmentPath = null;
            if ($attachment && ($attachment['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $storageDir = dirname(__DIR__) . '/storage/ticket-attachments';
                if (!is_dir($storageDir) && !mkdir($storageDir, 0700, true) && !is_dir($storageDir)) throw new RuntimeException('Attachment storage could not be initialized.');
                $storedName = bin2hex(random_bytes(24));
                $storedAttachmentPath = $storageDir . '/' . $storedName;
                if (!move_uploaded_file($attachment['tmp_name'], $storedAttachmentPath)) throw new RuntimeException('Attachment could not be stored.');
                $mime = (new finfo(FILEINFO_MIME_TYPE))->file($storedAttachmentPath) ?: 'application/octet-stream';
                $attStmt = $pdo->prepare('INSERT INTO hd_ticket_attachments(ticket_id,original_name,stored_name,mime_type,file_size,uploaded_by) VALUES(?,?,?,?,?,?)');
                $attStmt->execute([$id, basename((string)$attachment['name']), $storedName, $mime, (int)$attachment['size'], current_user_id()]);
            }
            $pdo->commit();
            hd_notify($pdo,$id,'created');
            flash('success',"Ticket {$num} was created successfully.");
            redirect('tickets.php');
        } catch(Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if (!empty($storedAttachmentPath) && is_file($storedAttachmentPath)) @unlink($storedAttachmentPath);
            $errors[]='Could not save the ticket. Please try again.';
        }
    }
}

$role = auth_user()['role'] ?? '';
$__scope = hd_ticket_scope();
if ($__scope === 'agent') $role = 'Helpdesk Agent'; elseif ($__scope === 'all') $role = 'Help Desk Manager/HICT';
$requestedStatus = trim((string)($_GET['status'] ?? 'all'));
$ticketStatuses = ['Open','Assigned','In Progress','Pending','Resolved','Closed','Cancelled'];
if ($requestedStatus !== 'all' && !in_array($requestedStatus, $ticketStatuses, true)) { $requestedStatus = 'all'; }
// A Helpdesk Agent is also a member of staff: the list holds the tickets assigned to him/her plus the tickets he/she raised.
// (Open tickets are unassigned, so "Open" shows only the agent's own raised tickets.)
if ($role === 'Helpdesk Agent') {
    $stmt=$pdo->prepare("SELECT t.*, CONCAT_WS(' ',e.firstname,e.middlename,e.surname) requester_name, c.name category, COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) assigned_name
     FROM hd_tickets t
     LEFT JOIN employees e ON e.id=t.requester_id
     LEFT JOIN hd_ticket_categories c ON c.id=t.category_id
     LEFT JOIN users u ON u.id=t.assigned_to
     WHERE (t.assigned_to=? OR t.requester_id=?) AND (? = 'all' OR t.status = ?)
     ORDER BY t.id DESC");
    $stmt->execute([(int)auth_user()['id'], hd_my_employee_id(), $requestedStatus, $requestedStatus]);
} elseif (hd_requester_scope()) {
    // Normal User: only the tickets he/she requested
    $stmt=$pdo->prepare("SELECT t.*, CONCAT_WS(' ',e.firstname,e.middlename,e.surname) requester_name, c.name category, COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) assigned_name
     FROM hd_tickets t
     LEFT JOIN employees e ON e.id=t.requester_id
     LEFT JOIN hd_ticket_categories c ON c.id=t.category_id
     LEFT JOIN users u ON u.id=t.assigned_to
     WHERE t.requester_id=? AND (? = 'all' OR t.status = ?)
     ORDER BY t.id DESC");
    $stmt->execute([hd_my_employee_id(), $requestedStatus, $requestedStatus]);
} else {
    $stmt=$pdo->prepare("SELECT t.*, CONCAT_WS(' ',e.firstname,e.middlename,e.surname) requester_name, c.name category, COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) assigned_name
     FROM hd_tickets t
     LEFT JOIN employees e ON e.id=t.requester_id
     LEFT JOIN hd_ticket_categories c ON c.id=t.category_id
     LEFT JOIN users u ON u.id=t.assigned_to
     WHERE (? = 'all' OR t.status = ?)
     ORDER BY t.id DESC");
    $stmt->execute([$requestedStatus, $requestedStatus]);
}
$tickets=$stmt->fetchAll();

require __DIR__ . '/../includes/header.php';
?>
<div class="settings-table-frame tickets-table-frame">
<div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
  <?php if ($requestedStatus === 'all' && $canCreateTicket): ?><div class="page-actions"><button type="button" class="btn btn-primary" data-modal-open="#createTicketModal">＋ Create New Ticket</button></div><?php endif; ?>
</div>

<?php if($errors): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $x):?><li><?=e($x)?></li><?php endforeach;?></ul><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
<?php endif; ?>

<div class="table-responsive">
<table id="ticketsTable" class="display primis-data-table" data-status-order="<?= $role === 'Helpdesk Agent' ? 'agent' : 'manager' ?>">
<thead><tr><th>S/no</th><th>Ticket</th><th>Requester</th><th>Category</th><th>Subject</th><th>Priority</th><th>Status</th><th>Assigned To</th><th>Date</th><th>Action</th></tr></thead>
<tbody>
<?php foreach($tickets as $rowNo=>$t): ?>
<tr>
<td class="text-center"><span class="sno-value"><?=($rowNo+1)?></span></td>
<td><strong><?=e($t['ticket_number'])?></strong></td>
<td><?=e($t['requester_name'])?></td>
<td><?=e($t['category'])?></td>
<td><?=e($t['subject'])?></td>
<td><span class="badge text-bg-<?= $t['priority']==='Critical'?'danger':($t['priority']==='High'?'warning':'secondary') ?>"><?=e($t['priority'])?></span></td>
<td><?=e($t['status'])?></td>
<td><?=e($t['assigned_name']??'Unassigned')?></td>
<td><?=e($t['created_at'])?></td>
<td class="action-cell user-action-cell"><?php $isTicketManager = in_array($role, ['Help Desk Manager/HICT','HICT','HICT Officer'], true); $canManagerUpdate = !$isTicketManager || in_array($t['status'], ['Open','Assigned','Resolved'], true); if ($role === 'Helpdesk Agent' && (int)($t['assigned_to'] ?? 0) !== (int)auth_user()['id']) $canManagerUpdate = false; /* an agent's own raised ticket: view (close / reopen) only */ ?><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false" aria-label="Actions for <?=e($t['ticket_number'])?>"><i class="fa fa-ellipsis-v"></i></button>
<ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?=e($t['ticket_number'])?></li>
<li><button class="dropdown-item task-act-view" type="button" data-ticket-modal="view" data-ticket-id="<?=$t['id']?>"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View Ticket</button></li>
<?php if($t['status']!=='Closed' && $canManagerUpdate && user_can('update_ticket')): ?><li><button class="dropdown-item task-act-edit" type="button" data-ticket-modal="update" data-ticket-id="<?=$t['id']?>"><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Update Ticket</button></li><?php endif; ?>
</ul></div></td>
</tr>
<?php endforeach; ?>
<?php if(!$tickets): ?><tr class="no-data-row"><td colspan="10" class="empty-state primis-empty-state">No data available in table</td></tr><?php endif;?>
</tbody>
<tfoot><tr><th>S/no</th><th>Ticket</th><th>Requester</th><th>Category</th><th>Subject</th><th>Priority</th><th>Status</th><th>Assigned To</th><th>Date</th><th>Action</th></tr></tfoot>
</table>
</div>
</div>

<div class="modal fade" id="createTicketModal" tabindex="-1" aria-hidden="true">
<div class="modal-dialog modal-md modal-dialog-centered modal-dialog-scrollable">
<div class="modal-content">
<div class="modal-header"><div><h2 class="modal-title fs-5" id="createTicketTitle">Create New Ticket</h2><p class="text-muted mb-0">Submit a new ICT support request.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<form method="post" id="createTicketForm" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create_ticket">
<div class="modal-body">
<div class="form-grid">
<?php if (hd_requester_scope()): ?><div class="field field-half"><label class="form-label">Requester</label><input class="form-control" value="<?= e((string)(auth_user()['full_name'] ?? '')) ?>" readonly><input type="hidden" name="requester_id" value="<?= (int)hd_my_employee_id() ?>"></div><?php else: ?><div class="field field-half"><label class="form-label">Requester Name *</label><div class="search-select" data-search-select data-url="api/search.php?type=employees" data-value-mode="id"><input class="form-control search-select-input" type="text" placeholder="Select or type to search..." autocomplete="off"><input type="hidden" name="requester_id" required><div class="search-results"></div></div></div><?php endif; ?>
<div class="field field-half"><label class="form-label">Category *</label><div class="search-select" data-search-select data-url="api/search.php?type=categories" data-value-mode="id"><input class="form-control search-select-input" type="text" placeholder="Select or type to search..." autocomplete="off"><input type="hidden" name="category_id" required><div class="search-results"></div></div></div>
<div class="field field-half"><label class="form-label">Priority *</label><div class="search-select" data-search-select data-url="api/search.php?type=priorities" data-value-mode="label"><input class="form-control search-select-input" type="text" placeholder="Select or type to search..." autocomplete="off"><input type="hidden" name="priority" required><div class="search-results"></div></div></div>
<div class="field field-half"><label class="form-label">Preferred Contact</label><div class="search-select" data-search-select data-url="api/search.php?type=contacts" data-value-mode="label"><input class="form-control search-select-input" type="text" placeholder="Select or type to search..." autocomplete="off"><input type="hidden" name="preferred_contact_method"><div class="search-results"></div></div></div>
<div class="field field-full"><label class="form-label">Subject *</label><input name="subject" maxlength="255" class="form-control" required></div>
<div class="field field-full"><label class="form-label">Description *</label><textarea name="description" rows="7" class="form-control" required></textarea></div>
<div class="field field-full"><label class="form-label" for="ticketAttachment">Attachment (optional, maximum 5 MB)</label><input id="ticketAttachment" type="file" name="attachment" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.gif,.txt,.csv,.doc,.docx,.xls,.xlsx"><div class="form-text">Allowed: PDF, images, Word, Excel, CSV and text files. Maximum 5 MB.</div></div>
</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Create Ticket</button></div>
</form>
</div></div></div>

<div class="modal fade" id="ticketModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><div id="ticketModalContent"></div></div></div></div>

<?php $openTicketId=(int)($_GET['ticket']??0); if($openTicketId>0): ?><script>document.addEventListener('DOMContentLoaded',function(){if(typeof loadTicketModal==='function')loadTicketModal('view',<?= $openTicketId ?>);});</script><?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
