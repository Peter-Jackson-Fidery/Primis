<?php
require_once __DIR__ . '/../../includes/auth.php'; require_login();
$id=(int)($_GET['id']??0);
$mode=$_GET['mode']??'view';
$stmt=$pdo->prepare("SELECT t.*,
CONCAT_WS(' ',e.firstname,e.middlename,e.surname) requester_name,
e.email_address requester_email, e.phone_number requester_phone,
title.title requester_title, d.name requester_department, ol.office_no requester_office,
c.name category, COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) assigned_name
FROM hd_tickets t
LEFT JOIN employees e ON e.id=t.requester_id
LEFT JOIN titles title ON title.id=e.title
LEFT JOIN departments d ON d.id=e.department
LEFT JOIN office_locations ol ON ol.id=e.office_location
LEFT JOIN hd_ticket_categories c ON c.id=t.category_id
LEFT JOIN users u ON u.id=t.assigned_to
WHERE t.id=?");
$stmt->execute([$id]); $t=$stmt->fetch();
if(!$t){http_response_code(404);exit('Ticket not found.');}
$user = auth_user();
$role = $user['role'] ?? '';
$isAdmin = false;   // System Administrator is a settings role, not a Help Desk role: tickets are handled by the Help Desk Manager/HICT and agents
$myRoles = array_merge([$role], user_role_names(current_user_id()));   // a person may hold several roles: check all of them, not only the one shown in the session
$isManager = (bool)array_intersect($myRoles, ['Help Desk Manager/HICT','HICT','HICT Officer']);
$isAgent = !$isManager && in_array('Helpdesk Agent', $myRoles, true);
$myEmp = hd_my_employee_id();
$isRequester = $myEmp > 0 && (int)$t['requester_id'] === $myEmp;   // the officer who submitted this ticket
$isRequesterAction = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['requester_action']);
if ($isAgent && !$isRequester && (int)($t['assigned_to'] ?? 0) !== (int)$user['id']) {
    http_response_code(403);
    exit('Access denied. This ticket is not assigned to you.');
}
// An agent's own raised ticket that is not assigned to him/her: view only (plus close / reopen as its requester), like any member of staff
if ($isAgent && (int)($t['assigned_to'] ?? 0) !== (int)$user['id'] && ($mode !== 'view' || ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isRequesterAction))) {
    http_response_code(403); exit('You can view the tickets you raised but not change them. Only the assigned Helpdesk Agent or the Help Desk Manager updates a ticket.');
}
if (hd_requester_scope()) {
    // Normal User: only own tickets, and read-only (the update view and every POST are refused)
    if ((int)($t['requester_id'] ?? 0) !== hd_my_employee_id()) { http_response_code(403); exit('Access denied. This is not your ticket.'); }
    if ($mode !== 'view' || ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isRequesterAction)) { http_response_code(403); exit('You can view your tickets but not change them.'); }
}
// The update window (and every change) needs the update permission: read-only roles such as the Internal Auditor only view.
if ($mode !== 'view' && !$isRequesterAction && !user_can('update_ticket')) { http_response_code(403); exit('Your role can view tickets but not change them.'); }
if ($mode === 'view' && !user_can('view_ticket')) {
    http_response_code(403); exit('You do not have permission to view tickets.');
}
// The requester opened his/her cancelled ticket: the bell notification is cleared (the ticket stays read-only)
if ($mode === 'view' && $isRequester && $t['status'] === 'Cancelled' && empty($t['cancel_seen_at'])) {
    try { $pdo->prepare('UPDATE hd_tickets SET cancel_seen_at=NOW(), updated_at=updated_at WHERE id=? AND cancel_seen_at IS NULL')->execute([$id]); }
    catch (Throwable $e) { /* column not installed yet: run database/migration_cancel_seen.sql */ }
}
if ($mode === 'update') {
    $statusScope = $pdo->prepare("SELECT ss.id FROM sub_submenus ss JOIN submenus s ON s.id=ss.submenu_id JOIN menus m ON m.id=s.menu_id WHERE m.menu='Helpdesk' AND s.submenu='Tickets' AND ss.sub_submenu=? LIMIT 1");
    try { $statusScope->execute([$t['status']]); $statusSubmenuId = $statusScope->fetchColumn(); }
    catch (Throwable $e) { $statusSubmenuId = false; }
    if ($statusSubmenuId && !user_can('update_ticket', null, null, (int)$statusSubmenuId)) {
        // Assigned-ticket manager updates are limited by the workflow below to reassignment/cancellation.
        // Require the general update permission, but do not let a legacy status-scoped view-only seed block this exception.
        if (!($isManager && $t['status'] === 'Assigned' && user_can('update_ticket'))) {
            http_response_code(403); exit('Your role does not permit updating tickets in this status.');
        }
    }
    // Managers may update Assigned tickets only to reassign them (or cancel with a required comment).
    // Other statuses remain locked for managers, except Open and Resolved workflows below.
}

if($mode==='update' && $isAgent && $t['status']==='Resolved'){ http_response_code(403); exit('Resolved tickets can no longer be updated by Helpdesk Agent.'); }


// ---- The officer who submitted the ticket: close it (satisfied) or reopen it (not satisfied) while it is Resolved ----
if ($isRequesterAction) {
    verify_csrf();
    if (!$isRequester) { http_response_code(403); exit('Only the officer who submitted this ticket can close or reopen it.'); }
    if (!user_can('view_ticket')) { http_response_code(403); exit('You do not have permission to view tickets.'); }
    if ($t['status'] !== 'Resolved') { http_response_code(422); exit('Only a Resolved ticket can be closed or reopened. Its current status is ' . $t['status'] . '.'); }
    $act = (string)$_POST['requester_action'];
    $done = static function (string $title, string $msg): void {
        echo '<div class="modal-header"><div><h3>' . htmlspecialchars($title) . '</h3><p>' . htmlspecialchars($msg) . '</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success mb-0">' . htmlspecialchars($msg) . '</div></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>';
    };
    if ($act === 'close') {
        $u = $pdo->prepare("UPDATE hd_tickets SET status='Closed', closed_at=NOW() WHERE id=? AND status='Resolved'");
        $u->execute([$id]);
        if ($u->rowCount() < 1) { http_response_code(409); exit('The ticket was already closed or changed. Please refresh the page.'); }
        write_audit_log('ticket.closed_by_requester', 'Requester closed ticket ' . $t['ticket_number']);
        hd_notify($pdo, $id, 'closed', ['closed_by' => 'requester']);
        flash('success', 'Ticket ' . $t['ticket_number'] . ' closed. Thank you for your feedback.');
        $done('Ticket Closed', 'The ticket was closed successfully.');
        exit;
    }
    if ($act === 'reopen') {
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (mb_strlen($reason) < 5) { http_response_code(422); exit('Please explain briefly why the issue is not resolved (at least 5 characters).'); }
        if (mb_strlen($reason) > 1000) { http_response_code(422); exit('The reason is too long (maximum 1000 characters).'); }
        $pdo->beginTransaction();
        try {
            // back to the very beginning of the Open stage: no agent, no resolved/closed dates
            $u = $pdo->prepare("UPDATE hd_tickets SET status='Open', assigned_to=NULL, resolved_at=NULL, closed_at=NULL, reopened_at=NOW(), reopen_count=reopen_count+1 WHERE id=? AND status='Resolved'");
            $u->execute([$id]);
            if ($u->rowCount() < 1) { $pdo->rollBack(); http_response_code(409); exit('The ticket was already closed or changed. Please refresh the page.'); }
            $pdo->prepare('INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)')->execute([$id, current_user_id(), 'Ticket reopened by the requester: ' . $reason]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); http_response_code(500); exit('Could not reopen the ticket.'); }
        write_audit_log('ticket.reopened', 'Requester reopened ticket ' . $t['ticket_number']);
        hd_notify($pdo, $id, 'reopened', ['reason' => $reason]);
        flash('success', 'Ticket ' . $t['ticket_number'] . ' reopened. It will be handled again from the Open stage.');
        $done('Ticket Reopened', 'The ticket was reopened and returned to the Open stage.');
        exit;
    }
    http_response_code(400); exit('Invalid action.');
}

if($_SERVER['REQUEST_METHOD']==='POST'){
 require_role(['Help Desk Manager/HICT','HICT','HICT Officer','Helpdesk Agent']);
 verify_csrf();
 if($mode!=='update'){http_response_code(400);exit('Invalid action.');}
 $old=$t['status'];
 $status=trim($_POST['status']??$old);
 $comment=trim($_POST['comment']??'');

 // Help Desk Manager/HICT has a deliberately narrow set of actions by current status.
 // Enforce this before processing any submitted fields so crafted requests cannot bypass the UI.
 if ($isManager) {
     if ($old === 'Open') {
         if (!in_array($status, ['Assigned','Cancelled'], true)) {
             http_response_code(422); exit('For Open tickets, select Assigned or Cancelled.');
         }
         if ($status === 'Assigned') {
             $assigned = (int)($_POST['assigned_to'] ?? 0);
             if (!$assigned) { http_response_code(422); exit('Select an Assigned Helpdesk Agent before assigning the ticket.'); }
             $techCheck=$pdo->prepare("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1 WHERE u.id=? AND u.is_active=1 AND r.role IN ('Help Desk Manager/HICT','Helpdesk Agent') LIMIT 1");
             $techCheck->execute([$assigned]);
             if (!$techCheck->fetchColumn()) { http_response_code(422); exit('Assigned Helpdesk Agent must be an active Help Desk Manager/HICT or Helpdesk Agent user.'); }
             $openCategory = (int)($_POST['category_id'] ?? 0);
             $openPriority = trim($_POST['priority'] ?? '');
             if ($openCategory < 1 || !in_array($openPriority, ['Low','Medium','High','Critical'], true)) {
                 http_response_code(422); exit('Select a valid Category and Priority.');
             }
             // Category and Priority remain editable and are saved with the assignment.
             $pdo->prepare("UPDATE hd_tickets SET category_id=?, priority=?, status='Assigned', assigned_to=?, resolved_at=NULL, closed_at=NULL WHERE id=? AND status='Open'")->execute([$openCategory,$openPriority,$assigned,$id]);
             flash('success','Ticket assigned successfully.'); hd_notify($pdo,$id,'assigned');
             echo '<div class="modal-header"><div><h3>Ticket Assigned</h3><p>The ticket was assigned successfully.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Ticket assigned successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
             exit;
         }
         // Category and Priority remain editable while Open. Cancellation always requires a comment/update.
         $openCategory = (int)($_POST['category_id'] ?? 0);
         $openPriority = trim($_POST['priority'] ?? '');
         if (!in_array($openPriority, ['Low','Medium','High','Critical'], true) || $openCategory < 1) {
             http_response_code(422); exit('Select a valid Category and Priority.');
         }
         if ($comment === '') {
             http_response_code(422); exit('A comment or update is required before cancelling this ticket.');
         }
         $pdo->beginTransaction();
         try {
             $pdo->prepare("UPDATE hd_tickets SET category_id=?, priority=?, status='Cancelled', assigned_to=NULL, resolved_at=NULL, closed_at=NULL WHERE id=? AND status='Open'")->execute([$openCategory, $openPriority, $id]);
             if ($comment !== '') $pdo->prepare('INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)')->execute([$id,current_user_id(),$comment]);
             $pdo->commit();
             flash('success','Ticket cancelled successfully.'); hd_notify($pdo,$id,'status',['status'=>'Cancelled','comment'=>$comment]);
             echo '<div class="modal-header"><div><h3>Ticket Cancelled</h3><p>The ticket was cancelled successfully.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Ticket cancelled successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
         } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); http_response_code(500); exit('Could not cancel ticket.'); }
         exit;
     }
     if ($old === 'Assigned') {
         if (!in_array($status, ['Assigned','Cancelled'], true)) {
             http_response_code(422); exit('For Assigned tickets, select Assigned to reassign or Cancelled to cancel.');
         }
         $openCategory = (int)($_POST['category_id'] ?? 0);
         $openPriority = trim($_POST['priority'] ?? '');
         if ($openCategory < 1 || !in_array($openPriority, ['Low','Medium','High','Critical'], true)) {
             http_response_code(422); exit('Select a valid Category and Priority.');
         }
         if ($status === 'Assigned') {
             $assigned = (int)($_POST['assigned_to'] ?? 0);
             if (!$assigned) { http_response_code(422); exit('Select an Assigned Helpdesk Agent before saving.'); }
             $techCheck=$pdo->prepare("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1 WHERE u.id=? AND u.is_active=1 AND r.role IN ('Help Desk Manager/HICT','Helpdesk Agent') LIMIT 1");
             $techCheck->execute([$assigned]);
             if (!$techCheck->fetchColumn()) { http_response_code(422); exit('Assigned Helpdesk Agent must be an active Help Desk Manager/HICT or Helpdesk Agent user.'); }
             if ($comment !== '') { http_response_code(422); exit('Comments/updates are not allowed when reassigning an Assigned ticket.'); }
             $pdo->prepare("UPDATE hd_tickets SET category_id=?, priority=?, assigned_to=? WHERE id=? AND status='Assigned'")->execute([$openCategory,$openPriority,$assigned,$id]);
             flash('success','Assigned ticket reassigned successfully.'); hd_notify($pdo,$id,'assigned');
             echo '<div class="modal-header"><div><h3>Ticket Reassigned</h3><p>The ticket remains Assigned.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Ticket reassigned successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
             exit;
         }
         if ($comment === '') { http_response_code(422); exit('A comment or update is required before cancelling this ticket.'); }
         $pdo->beginTransaction();
         try {
             $pdo->prepare("UPDATE hd_tickets SET category_id=?, priority=?, status='Cancelled', assigned_to=NULL, resolved_at=NULL, closed_at=NULL WHERE id=? AND status='Assigned'")->execute([$openCategory,$openPriority,$id]);
             $pdo->prepare('INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)')->execute([$id,current_user_id(),$comment]);
             $pdo->commit();
             flash('success','Ticket cancelled successfully.'); hd_notify($pdo,$id,'status',['status'=>'Cancelled','comment'=>$comment]);
             echo '<div class="modal-header"><div><h3>Ticket Cancelled</h3><p>The ticket was cancelled successfully.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Ticket cancelled successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
         } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); http_response_code(500); exit('Could not cancel ticket.'); }
         exit;
     }
     if ($old === 'Resolved') {
         // Only Resolved -> Assigned permits reassignment and an optional comment.
         // If the submitted status remains Resolved, retain the original Helpdesk Agent and ignore all other fields.
         if ($status === 'Resolved') {
             if ($comment !== '') { http_response_code(422); exit('Comments/updates are allowed only when changing Resolved to Assigned.'); }
             flash('success','Resolved ticket unchanged.');
             echo '<div class="modal-header"><div><h3>Ticket Unchanged</h3><p>The ticket remains Resolved with its original Helpdesk Agent.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">The ticket remains Resolved. No changes were saved.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
             exit;
         }
         if ($status !== 'Assigned') { http_response_code(422); exit('For Resolved tickets, select Resolved or Assigned.'); }
         $assigned = (int)($_POST['assigned_to'] ?? 0);
         if (!$assigned) { http_response_code(422); exit('Select a Helpdesk Agent to keep or reassign this ticket.'); }
         $techCheck=$pdo->prepare("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1 WHERE u.id=? AND u.is_active=1 AND r.role IN ('Help Desk Manager/HICT','Helpdesk Agent') LIMIT 1");
         $techCheck->execute([$assigned]);
         if (!$techCheck->fetchColumn()) { http_response_code(422); exit('Assigned Helpdesk Agent must be an active Help Desk Manager/HICT or Helpdesk Agent user.'); }
         $pdo->beginTransaction();
         try {
             $pdo->prepare("UPDATE hd_tickets SET status='Assigned', assigned_to=?, resolved_at=NULL, closed_at=NULL WHERE id=? AND status='Resolved'")->execute([$assigned,$id]);
             if ($comment !== '') $pdo->prepare('INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)')->execute([$id,current_user_id(),$comment]);
             $pdo->commit();
         } catch (Throwable $e) {
             if ($pdo->inTransaction()) $pdo->rollBack();
             http_response_code(500); exit('Could not update the Resolved ticket.');
         }
         flash('success','Resolved ticket reassigned successfully.'); hd_notify($pdo,$id,'assigned');
         echo '<div class="modal-header"><div><h3>Ticket Reassigned</h3><p>The ticket status is now Assigned.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Ticket reassigned successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
         exit;
     }
     http_response_code(403); exit('Help Desk Manager/HICT cannot modify tickets in this status.');
 }
 if($old==='Closed'){http_response_code(403);exit('Closed tickets cannot be updated.');}

 if ($isAgent) {
     if ($old === 'Resolved') {
         http_response_code(403);
         exit('Resolved tickets can no longer be updated by Helpdesk Agent.');
     }
     // From Assigned, the assigned Helpdesk Agent may move the ticket to one of
     // these statuses. Assigned is intentionally not offered as a selectable status.
     $allowedStatuses = $old === 'Assigned'
         ? ['Pending','In Progress','Resolved','Cancelled']
         : ['In Progress','Pending','Resolved','Cancelled'];
     if (!in_array($status, $allowedStatuses, true)) {
         http_response_code(422);
         exit('Invalid status for Helpdesk Agent.');
     }
     // Pending and In Progress do not accept comments. Resolved and Cancelled
     // require a comment/update. Closed is applied automatically after 24 hours.
     $commentRequired = in_array($status, ['Resolved','Cancelled'], true);
     if ($commentRequired && $comment === '') {
         http_response_code(422);
         exit('A comment or update is required when selecting Resolved or Cancelled.');
     }
     if (!$commentRequired && $comment !== '') {
         http_response_code(422);
         exit('Comments/updates are not available when selecting Pending or In Progress.');
     }
     $pdo->beginTransaction();
     try {
         $resolvedAt = $status === 'Resolved' ? ($t['resolved_at'] ?: date('Y-m-d H:i:s')) : null;
         $closedAt = null;
         $pdo->prepare("UPDATE hd_tickets SET status=?,resolved_at=?,closed_at=? WHERE id=? AND assigned_to=?")
             ->execute([$status,$resolvedAt,$closedAt,$id,(int)$user['id']]);
         if($comment!=='') $pdo->prepare("INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)")->execute([$id,current_user_id(),$comment]);
         $pdo->commit();
         flash('success','Ticket updated successfully.'); if ($status==='Resolved' && $old!=='Resolved') hd_notify($pdo,$id,'resolved',['summary'=>$comment]); elseif (in_array($status,['In Progress','Pending','Cancelled'],true) && $old!==$status) hd_notify($pdo,$id,'status',['status'=>$status,'comment'=>$comment]);
         echo '<div class="modal-header"><div><h3>Ticket Updated</h3><p>The ticket was updated successfully.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Changes saved successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
     } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();http_response_code(500);exit('Could not update ticket.');}
     exit;
 }

 // Manager/System Administrator can update the ticket fields below.
 if (!$isManager && !$isAdmin) { http_response_code(403); exit('Access denied.'); }
 $priority=trim($_POST['priority']??$t['priority']);
 $category=(int)($_POST['category_id']??$t['category_id']);
 $assigned=array_key_exists('assigned_to',$_POST) ? ((int)$_POST['assigned_to'] ?: null) : ($t['assigned_to'] ? (int)$t['assigned_to'] : null);

 // Preferred Contact, Subject and Description are immutable after ticket creation.
 $preferred=$t['preferred_contact_method']??null;
 $subject=$t['subject'];
 $description=$t['description'];

 if ($isAdmin) {
     $valid=['Open','Assigned','In Progress','Pending','Resolved','Cancelled'];
     if(!in_array($status,$valid,true)){http_response_code(422);exit('Invalid status.');}
     if($comment!=='' && !($old==='Resolved' && $status==='Assigned')){ http_response_code(422); exit('Comments or updates can be added only when changing a Resolved ticket back to Assigned.'); }
 }

 if(!in_array($priority,['Low','Medium','High','Critical'],true)||$category<1){ http_response_code(422);exit('Invalid ticket data.');}

 // Any supplied Helpdesk Agent must be an active role 2 or role 3 user.
 if($assigned!==null){
     $techCheck=$pdo->prepare("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1 WHERE u.id=? AND u.is_active=1 AND r.role IN ('Help Desk Manager/HICT','Helpdesk Agent') LIMIT 1");
     $techCheck->execute([$assigned]);
     if(!$techCheck->fetchColumn()){
         http_response_code(422);
         exit('Assigned Helpdesk Agent must be an active Help Desk Manager/HICT or Helpdesk Agent user.');
     }
 }

 $pdo->beginTransaction();
 try{
  $pdo->prepare("UPDATE hd_tickets SET category_id=?,status=?,priority=?,assigned_to=?,resolved_at=CASE WHEN ?='Resolved' THEN COALESCE(resolved_at,NOW()) ELSE NULL END,closed_at=CASE WHEN ?='Closed' THEN COALESCE(closed_at,NOW()) ELSE NULL END WHERE id=?")
      ->execute([$category,$status,$priority,$assigned,$status,$status,$id]);
  if($comment!=='' && $old!=='Open') $pdo->prepare("INSERT INTO hd_ticket_comments(ticket_id,commented_by,comment) VALUES(?,?,?)")->execute([$id,current_user_id(),$comment]);
  $pdo->commit();
  flash('success','Ticket updated successfully.'); if ($status==='Resolved' && $old!=='Resolved') hd_notify($pdo,$id,'resolved'); elseif ($status==='Assigned' && $assigned!==null && ($old!=='Assigned' || (int)$assigned!==(int)$t['assigned_to'])) hd_notify($pdo,$id,'assigned'); elseif (in_array($status,['In Progress','Pending','Cancelled'],true) && $old!==$status) hd_notify($pdo,$id,'status',['status'=>$status,'comment'=>$comment]);
  echo '<div class="modal-header"><div><h3>Ticket Updated</h3><p>The ticket was updated successfully.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><div class="alert alert-success">Changes saved successfully.</div></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Close</button></div>';
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();http_response_code(500);exit('Could not update ticket.');}
 exit;
}
if($mode==='view'){
 $as=$pdo->prepare('SELECT id,original_name,file_size,created_at FROM hd_ticket_attachments WHERE ticket_id=? ORDER BY id DESC'); $as->execute([$id]); $attachments=$as->fetchAll();
 $cs=$pdo->prepare("SELECT tc.*,COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) username FROM hd_ticket_comments tc LEFT JOIN users u ON u.id=tc.commented_by WHERE tc.ticket_id=? ORDER BY tc.id DESC"); $cs->execute([$id]); $comments=$cs->fetchAll();
?>
<div class="modal-header"><div><h3><?=e($t['ticket_number'])?></h3><p><?=e($t['subject'])?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="ticket-section-title">Requester Information</div>
<div class="detail-grid detail-grid-three">
<div><span class="detail-label">Requester</span><div class="detail-value"><?=e($t['requester_name'])?></div></div>
<div><span class="detail-label">Email Address</span><div class="detail-value"><?=e($t['requester_email']??'—')?></div></div>
<div><span class="detail-label">Phone Number</span><div class="detail-value"><?=e($t['requester_phone']??'—')?></div></div>
<div><span class="detail-label">Title</span><div class="detail-value"><?=e($t['requester_title']??'—')?></div></div>
<div><span class="detail-label">Department</span><div class="detail-value"><?=e($t['requester_department']??'—')?></div></div>
<div><span class="detail-label">Office Location</span><div class="detail-value"><?=e($t['requester_office']??'—')?></div></div>
</div>
<hr>
<div class="ticket-section-title">Ticket Information</div>
<div class="detail-grid detail-grid-three">
<div><span class="detail-label">Category</span><div class="detail-value"><?=e($t['category'])?></div></div>
<div><span class="detail-label">Priority</span><div class="detail-value"><?=e($t['priority'])?></div></div>
<div><span class="detail-label">Status</span><div class="detail-value"><?=e($t['status'])?></div></div>
<div><span class="detail-label">Assigned To</span><div class="detail-value"><?=e($t['assigned_name']??'Unassigned')?></div></div>
<div><span class="detail-label">Preferred Contact</span><div class="detail-value"><?=e($t['preferred_contact_method']??'')?></div></div>
<div><span class="detail-label">Created</span><div class="detail-value"><?=e($t['created_at'])?></div></div>
<div><span class="detail-label">Updated</span><div class="detail-value"><?=e($t['updated_at'])?></div></div>
<div><span class="detail-label">Resolved</span><div class="detail-value"><?=e($t['resolved_at']??'—')?></div></div>
<div><span class="detail-label">Closed</span><div class="detail-value"><?=e($t['closed_at']??'—')?></div></div>
</div>
<hr>
<?php
 // Stage-by-stage flow of the ticket (from hd_ticket_history; falls back to the ticket's own timestamps)
 $hist=[]; try { $hs=$pdo->prepare("SELECT h.*, COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) username FROM hd_ticket_history h LEFT JOIN users u ON u.id=h.assigned_to WHERE h.ticket_id=? ORDER BY h.id"); $hs->execute([$id]); $hist=$hs->fetchAll(); } catch (Throwable $e) { $hist=[]; }
 $cycleHist=$hist; $openAt=$t['created_at'];
 if ((int)($t['reopen_count']??0)>0) { foreach ($hist as $hi=>$h) if ($h['to_status']==='Open' && $h['from_status']!==null) { $cycleHist=array_slice($hist,$hi+1); $openAt=$h['created_at']; } }   // after a reopen the flow starts again from Open
 $reached=['Open'=>$openAt];
 foreach ($cycleHist as $h) { if (!isset($reached[$h['to_status']])) $reached[$h['to_status']]=$h['created_at']; }
 if (!empty($t['resolved_at']) && !isset($reached['Resolved'])) $reached['Resolved']=$t['resolved_at'];
 if (!empty($t['closed_at']) && !isset($reached['Closed'])) $reached['Closed']=$t['closed_at'];
 $reached[$t['status']] = $reached[$t['status']] ?? $t['updated_at'];
 $flow=['Open','Assigned','In Progress','Resolved','Closed'];
 if ($t['status']==='Cancelled') $flow=['Open','Assigned','In Progress','Cancelled'];
 $order=array_flip($flow); $curIdx = $order[$t['status']] ?? ($t['status']==='Pending' ? $order['In Progress'] : 0);
?>
<div class="ticket-section-title">Ticket Progress</div>
<ol class="tk-flow">
<?php foreach ($flow as $i=>$st): $done=isset($reached[$st]) || $i<$curIdx; $isCur=($st===$t['status']) || ($t['status']==='Pending' && $st==='In Progress'); ?>
<li class="<?= $done?'is-done':'' ?> <?= $isCur?'is-current':'' ?> <?= $st==='Cancelled'?'is-cancelled':'' ?>"><span class="tk-dot"><i class="fa <?= $st==='Cancelled'?'fa-times':($done?'fa-check':'fa-circle-o') ?>"></i></span><span class="tk-name"><?= e($st==='In Progress' && $t['status']==='Pending' ? 'Pending' : $st) ?></span><small><?= isset($reached[$st]) ? e(date('d M Y H:i', strtotime((string)$reached[$st]))) : '—' ?></small></li>
<?php endforeach; ?>
</ol>
<?php if ($hist): ?><details class="tk-history"><summary>Full history (<?= count($hist) ?>)</summary><ul>
<?php foreach (array_reverse($hist) as $h): ?><li><span class="tk-h-when"><?= e(date('d M Y H:i', strtotime((string)$h['created_at']))) ?></span> <?= $h['from_status']===null ? 'Ticket created as <strong>'.e($h['to_status']).'</strong>' : (($h['from_status']!==$h['to_status']) ? e($h['from_status']).' &rarr; <strong>'.e($h['to_status']).'</strong>' : 'Reassigned') ?><?= !empty($h['username']) && !hd_requester_scope() ? ' <span class="text-muted">· '.e($h['username']).'</span>' : '' ?></li><?php endforeach; ?>
</ul></details><?php endif; ?>
<hr><span class="detail-label">Description</span><div class="ticket-description detail-value"><?=nl2br(e($t['description']))?></div>
<?php if ($attachments): ?><div class="ticket-attachments-section mt-3"><span class="detail-label">Attachments</span><ul class="list-group mt-2"><?php foreach($attachments as $a): ?><li class="list-group-item d-flex justify-content-between align-items-center gap-3"><span><i class="fa fa-paperclip me-2" aria-hidden="true"></i><?=e($a['original_name'])?> <small class="text-muted">(<?=number_format(((int)$a['file_size'])/1024, 0)?> KB)</small></span><a class="btn btn-sm btn-outline-primary" href="download-attachment.php?id=<?=(int)$a['id']?>" data-no-loading>Download</a></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="ticket-comments-section"><span class="detail-label">Comments / Updates</span>
<div class="ticket-comments-list">
<?php if($comments): foreach($comments as $c): ?><div class="comment-item"><strong><?=e($c['username']??'System')?></strong><small><?=e($c['created_at'])?></small><div><?=nl2br(e($c['comment']))?></div></div><?php endforeach; else: ?><p class="small text-muted mb-0">No comments or updates yet.</p><?php endif;?>
</div></div>
<?php if ($isRequester && $t['status']==='Resolved'): $autoAt = $t['resolved_at'] ? date('d M Y, H:i', strtotime((string)$t['resolved_at'] . ' +24 hours')) : ''; ?>
<form id="requesterActionForm" class="requester-actions mt-3" autocomplete="off"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
<div class="alert alert-info mb-2"><i class="fa fa-info-circle me-1"></i> This ticket was marked <strong>Resolved</strong>. If you are satisfied, close it. If the issue is not solved, reopen it and it will go back to the Open stage.<?= $autoAt ? ' If you do nothing, it will be closed automatically on <strong>'.e($autoAt).'</strong>.' : '' ?></div>
<div id="reopenBox" class="mb-2 d-none"><label class="form-label" for="reopenReason">Why are you reopening this ticket? *</label><textarea class="form-control" id="reopenReason" name="reason" rows="3" maxlength="1000" placeholder="Briefly explain what is still not working."></textarea></div>
<div class="d-flex flex-wrap gap-2"><button type="submit" name="requester_action" value="close" class="btn btn-success"><i class="fa fa-check-circle me-1"></i> Close ticket</button><button type="button" id="reopenToggle" class="btn btn-warning"><i class="fa fa-undo me-1"></i> Reopen ticket</button><button type="submit" name="requester_action" value="reopen" id="reopenConfirm" class="btn btn-warning d-none"><i class="fa fa-undo me-1"></i> Confirm reopen</button></div>
<div id="requesterActionMsg" class="small text-danger mt-2"></div></form>
<?php endif; ?>
<div class="modal-footer ticket-view-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
<?php
} else {
 if($t['status']==='Closed'){http_response_code(403);exit('Closed tickets cannot be updated.');}
 if($isManager && !in_array($t['status'], ['Open','Assigned','Resolved'], true)){http_response_code(403);exit('Help Desk Manager/HICT cannot modify tickets in this status.');}
 $users=$pdo->query("SELECT DISTINCT u.id,COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) username,r.id role_id FROM users u INNER JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 INNER JOIN roles r ON r.id=ur.role_id WHERE u.is_active=1 AND r.is_active=1 AND r.role IN ('Help Desk Manager/HICT','Helpdesk Agent') ORDER BY 2")->fetchAll();
 $categories=$pdo->query("SELECT id,name FROM hd_ticket_categories WHERE is_active=1 ORDER BY name")->fetchAll();
 $cs=$pdo->prepare("SELECT tc.*,COALESCE((SELECT CONCAT_WS(' ',ue.firstname,ue.surname) FROM employees ue WHERE ue.id=u.employee_id),u.username) username FROM hd_ticket_comments tc LEFT JOIN users u ON u.id=tc.commented_by WHERE tc.ticket_id=? ORDER BY tc.id DESC"); $cs->execute([$id]); $comments=$cs->fetchAll();
 $as=$pdo->prepare('SELECT id,original_name,file_size,created_at FROM hd_ticket_attachments WHERE ticket_id=? ORDER BY id DESC'); $as->execute([$id]); $attachments=$as->fetchAll();
?>
<div class="modal-header"><div><h3>Update Ticket</h3><p><?=e($t['ticket_number'])?> · <?=e($t['subject'])?></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<form id="updateTicketForm" method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
<div class="modal-body">
<div class="ticket-section-title">Requester Information</div>
<div class="detail-grid detail-grid-three requester-readonly-grid">
<div><span class="detail-label">Requester</span><div class="detail-value"><?=e($t['requester_name'])?></div></div>
<div><span class="detail-label">Email Address</span><div class="detail-value"><?=e($t['requester_email']??'—')?></div></div>
<div><span class="detail-label">Phone Number</span><div class="detail-value"><?=e($t['requester_phone']??'—')?></div></div>
<div><span class="detail-label">Title</span><div class="detail-value"><?=e($t['requester_title']??'—')?></div></div>
<div><span class="detail-label">Department</span><div class="detail-value"><?=e($t['requester_department']??'—')?></div></div>
<div><span class="detail-label">Office Location</span><div class="detail-value"><?=e($t['requester_office']??'—')?></div></div>
</div>
<hr>
<div class="ticket-section-title">Ticket Update</div>
<div class="form-grid form-grid-three">
<?php if($isManager): ?>
<?php if(in_array($t['status'], ['Open','Assigned'], true)): ?>
<div class="field"><label class="form-label">Category</label><select name="category_id" id="managerTicketCategory" data-original-value="<?=$t['category_id']?>" class="form-select" required><?php foreach($categories as $c):?><option value="<?=$c['id']?>" <?=$t['category_id']==$c['id']?'selected':''?>><?=e($c['name'])?></option><?php endforeach;?></select></div>
<div class="field"><label class="form-label">Priority</label><select name="priority" id="managerTicketPriority" data-original-value="<?=e($t['priority'])?>" class="form-select" required><?php foreach(['Low','Medium','High','Critical'] as $p):?><option value="<?=$p?>" <?=$t['priority']===$p?'selected':''?>><?=$p?></option><?php endforeach;?></select></div>
<div class="field"><label class="form-label">Status</label><select name="status" id="managerTicketStatus" class="form-select" required><option value="" selected disabled>Select status</option><option value="Assigned">Assigned</option><option value="Cancelled">Cancelled</option></select></div>
<div class="field" id="managerAssignedHelpdeskAgentField"><label class="form-label">Assigned Helpdesk Agent</label><select name="assigned_to" id="managerAssignedHelpdeskAgent" class="form-select"><option value="">Unassigned — select Helpdesk Agent</option><?php foreach($users as $u):?><option value="<?=$u['id']?>" <?=((int)$t['assigned_to']===(int)$u['id'])?'selected':''?>><?=e($u['username'])?></option><?php endforeach;?></select></div>
<?php else: ?>
<div class="field"><label class="form-label">Category</label><input class="form-control" value="<?=e($t['category'])?>" disabled></div>
<div class="field"><label class="form-label">Priority</label><input class="form-control" value="<?=e($t['priority'])?>" disabled></div>
<div class="field"><label class="form-label">Status</label><select name="status" id="managerTicketStatus" class="form-select" required><option value="Resolved" selected>Resolved</option><option value="Assigned">Assigned</option></select><div class="form-text text-muted">Reassignment and comments are available only when changing to Assigned.</div></div>
<div class="field"><label class="form-label">Assigned Helpdesk Agent</label><select name="assigned_to" id="managerAssignedHelpdeskAgent" data-original-value="<?=e((string)($t['assigned_to'] ?? ''))?>" class="form-select" disabled required><option value="">Select Helpdesk Agent</option><?php foreach($users as $u):?><option value="<?=$u['id']?>" <?=((int)$t['assigned_to']===(int)$u['id'])?'selected':''?>><?=e($u['username'])?></option><?php endforeach;?></select></div>
<?php endif; ?>
<?php elseif($isAdmin): ?>
<div class="field"><label class="form-label">Category</label><select name="category_id" class="form-select" required><?php foreach($categories as $c):?><option value="<?=$c['id']?>" <?=$t['category_id']==$c['id']?'selected':''?>><?=e($c['name'])?></option><?php endforeach;?></select></div>
<div class="field"><label class="form-label">Status</label><select name="status" class="form-select" required <?=($t['status']==='Resolved'?'disabled':'')?>><option value="Open" disabled>Open</option><?php foreach(['Assigned','In Progress','Pending','Resolved','Cancelled'] as $s):?><option <?=($t['status']===$s?'selected':'')?> value="<?=e($s)?>"><?=e($s)?></option><?php endforeach;?></select></div>
<div class="field"><label class="form-label">Priority</label><select name="priority" class="form-select" required><?php foreach(['Low','Medium','High','Critical'] as $p):?><option value="<?=$p?>" <?=$t['priority']===$p?'selected':''?>><?=$p?></option><?php endforeach;?></select></div>
<div class="field"><label class="form-label">Assigned Helpdesk Agent</label><select name="assigned_to" class="form-select"><option value="">Unassigned</option><?php foreach($users as $u):?><option value="<?=$u['id']?>" <?=((int)$t['assigned_to']===(int)$u['id'])?'selected':''?>><?=e($u['username'])?></option><?php endforeach;?></select></div>
<?php else: ?>
<div class="field"><label class="form-label">Status</label><select name="status" id="agentTicketStatus" class="form-select" required><?php foreach(['In Progress','Pending','Resolved','Cancelled'] as $s): ?><option value="<?=e($s)?>" <?=($t['status']===$s || ($t['status']==='Assigned' && $s==='In Progress'))?'selected':''?>><?=e($s)?></option><?php endforeach; ?></select></div>
<div class="field field-full"><div class="alert alert-info mb-0"><i class="fa fa-info-circle me-1"></i> From Assigned, choose Pending or In Progress without a comment. A comment/update is mandatory for Resolved or Cancelled. Tickets close automatically 24 hours after Resolved.</div></div>
<?php endif; ?>
<div class="field"><label class="form-label">Preferred Contact</label><input class="form-control" value="<?=e($t['preferred_contact_method']??'')?>" disabled></div>
<div class="field field-full"><label class="form-label">Subject</label><input class="form-control" value="<?=e($t['subject'])?>" disabled></div>
<div class="field field-full"><label class="form-label">Description</label><textarea class="form-control" rows="6" disabled><?=e($t['description'])?></textarea></div>
<?php if ($attachments): ?><div class="field field-full ticket-attachments-section"><span class="detail-label">Attachments</span><ul class="list-group mt-2"><?php foreach($attachments as $a): ?><li class="list-group-item d-flex justify-content-between align-items-center gap-3 flex-wrap"><span class="text-break"><i class="fa fa-paperclip me-2" aria-hidden="true"></i><?=e($a['original_name'])?> <small class="text-muted">(<?=number_format(((int)$a['file_size'])/1024, 0)?> KB)</small></span><a class="btn btn-sm btn-outline-primary" href="download-attachment.php?id=<?=(int)$a['id']?>" data-no-loading>Download</a></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="field field-full update-history-section <?=($t['status']==='Open' ? 'd-none' : '')?>"><label class="form-label">Previous Comments / Updates</label><div class="ticket-comments-list update-comments-list"><?php if($comments): foreach($comments as $c): ?><div class="comment-item"><strong><?=e($c['username']??'System')?></strong><small><?=e($c['created_at'])?></small><div><?=nl2br(e($c['comment']))?></div></div><?php endforeach; else: ?><p class="small text-muted mb-0">No previous comments or updates.</p><?php endif; ?></div></div>
<?php $agentCommentVisible = $isAgent && in_array($t['status'], ['Resolved','Cancelled'], true); $commentClass = ($isManager && $t['status']==='Resolved') ? 'd-none' : (($isManager && in_array($t['status'], ['Open','Assigned'], true)) ? 'd-none' : ($agentCommentVisible ? '' : 'd-none')); ?>
<div class="field field-full update-comment-section <?=$commentClass?>"><label class="form-label">Add New Comment / Update</label><textarea name="comment" id="ticketCommentField" class="form-control" rows="4" placeholder="Enter a comment or update note."></textarea><div class="form-text" id="ticketCommentHelp" data-role="<?=e($role)?>" data-current-status="<?=e($t['status'])?>">A comment/update is required for Resolved or Cancelled; it is not available for Pending or In Progress. Tickets close automatically 24 hours after Resolved.</div></div>
</div></div><div class="modal-footer ticket-update-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary">Update Ticket</button></div></form>
<?php } ?>
