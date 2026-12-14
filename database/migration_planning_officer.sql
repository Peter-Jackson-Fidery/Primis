-- PRIMIS: Planning Officer role = every permission of AAS PC EXCEPT forwarding to the RAS
-- ("Forward analyzed fund requests to RAS", "Forward analyzed implementation report to RAS").
-- The Planning Officer analyses (and can return to HoS/HoU); the AAS PC forwards to the RAS. Safe to run again.

START TRANSACTION;
INSERT INTO roles (role, responsibilities, is_active)
SELECT 'Planning Officer', 'Analyses fund requests and implementation reports, and can return them to HoS/HoU. Forwarding to the RAS is done by the AAS PC.', 1
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE role = 'Planning Officer');
SET @po := (SELECT id FROM roles WHERE role = 'Planning Officer');
SET @aas := (SELECT id FROM roles WHERE role = 'AAS PC');

INSERT INTO role_permissions (role_id, permission_id, is_active)
SELECT @po, rp.permission_id, 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
WHERE rp.role_id = @aas AND rp.is_active = 1
  AND p.permission_name NOT IN ('Forward analyzed fund requests to RAS', 'Forward analyzed implementation report to RAS')
ON DUPLICATE KEY UPDATE is_active = 1;
COMMIT;

-- check: the two roles side by side (the Planning Officer must lack only the two forward permissions)
SELECT r.role, COUNT(*) AS permissions FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
WHERE r.role IN ('AAS PC', 'Planning Officer') AND rp.is_active = 1 GROUP BY r.role;
SELECT p.permission_name AS aas_pc_only FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
WHERE rp.role_id = @aas AND rp.is_active = 1
  AND rp.permission_id NOT IN (SELECT permission_id FROM role_permissions WHERE role_id = @po AND is_active = 1);
