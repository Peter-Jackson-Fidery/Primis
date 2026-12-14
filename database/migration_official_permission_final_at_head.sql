-- Official Permission: the head of section / unit makes the final decision for staff; the RAS decides only the requests of heads.

UPDATE permissions SET permission_name = 'Approve staff official permission', description = 'As head of section / unit, approve or refuse the official permission requests of your staff. Your decision is final.'
  WHERE permission_name = 'Recommend official permission';
UPDATE permissions SET description = 'As Regional Administrative Secretary, approve or refuse the official permission requests of heads of section / unit. Your decision is final.'
  WHERE permission_name = 'Approve official permission';
UPDATE sub_submenus ss JOIN submenus s ON s.id = ss.submenu_id AND s.submenu = 'Official Permission'
  SET ss.sub_submenu = 'HoS/HoU Approval' WHERE ss.sub_submenu = 'Recommendation';
