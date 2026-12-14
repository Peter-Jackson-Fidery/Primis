-- PRIMIS: clearer official permission approval names - each says whose requests are approved and by whom.
--   Staff requests end at their HoS/HoU; HoS/HoU requests end at RAS.
-- Nobody gains or loses access; only the names change. Safe to run again.

START TRANSACTION;
UPDATE permissions SET permission_name = 'Approve staff official permission (by HoS/HoU)',
       description = 'As head of section / unit, approve or refuse the official permission requests of your staff. Your decision is final.'
WHERE permission_name = 'Approve staff official permission';

UPDATE permissions SET permission_name = 'Approve HoS/HoU official permission (by RAS)',
       description = 'As Regional Administrative Secretary, approve or refuse the official permission requests of heads of section / unit. Your decision is final.'
WHERE permission_name = 'Approve official permission';

-- holders sign in again (the permission names in their session changed)
UPDATE users u SET u.auth_version = u.auth_version + 1
WHERE EXISTS (SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id AND rp.is_active = 1 JOIN permissions p ON p.id = rp.permission_id
              WHERE ur.user_id = u.id AND ur.is_active = 1 AND p.permission_name IN ('Approve staff official permission (by HoS/HoU)', 'Approve HoS/HoU official permission (by RAS)'))
  AND NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'permissions.renamed' AND description LIKE 'Official permission approvals renamed%');

INSERT INTO audit_logs (user_id, event_type, description)
SELECT NULL, 'permissions.renamed', 'Official permission approvals renamed: "Approve staff official permission" -> "Approve staff official permission (by HoS/HoU)"; "Approve official permission" -> "Approve HoS/HoU official permission (by RAS)"'
WHERE NOT EXISTS (SELECT 1 FROM audit_logs WHERE event_type = 'permissions.renamed' AND description LIKE 'Official permission approvals renamed%');
COMMIT;

SELECT p.permission_name, (SELECT GROUP_CONCAT(r.role) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE rp.permission_id = p.id AND rp.is_active = 1) AS holders
FROM permissions p WHERE p.permission_name LIKE '%official permission%';
