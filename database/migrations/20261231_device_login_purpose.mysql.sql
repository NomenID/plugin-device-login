ALTER TABLE `device_login_requests`
  MODIFY COLUMN `code` char(3) NOT NULL,
  ADD COLUMN `purpose` varchar(16) NOT NULL DEFAULT 'login' AFTER `user_id`;
