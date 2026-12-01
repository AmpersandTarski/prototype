-- The rights of the database users in the scenario shared-database, one user per application,
-- as `ampersand deploy` generates them (db-init/01-grants.sh):
--   the application of Campus has its own database, on which School and Library land;
--   Town has its own database and reads Campus, because School states the classification of the members.
-- So Town installs only when it leaves that classification to the application of Campus (OK-38).
CREATE USER 'campus'@'%' IDENTIFIED BY 'ampersand';
CREATE USER 'town'@'%' IDENTIFIED BY 'ampersand';

GRANT ALL PRIVILEGES ON `campus`.* TO 'campus'@'%';

GRANT ALL PRIVILEGES ON `town`.* TO 'town'@'%';
GRANT SELECT ON `campus`.* TO 'town'@'%';
