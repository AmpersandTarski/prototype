# Office includes Registry. Two front-ends talk to two back-ends; run-deployment.sh checks the front-ends
# (deployment-checks.sh), because only `ampersand deploy` makes them. This runner checks the back-ends.

kind() { sql "$1" "SELECT TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$2'"; }

install_all

expect "Registry stores the persons in a table of its own" "BASE TABLE" "$(kind registry person)"
expect "Office knows the persons of Registry by a view on that table" "VIEW" "$(kind office registry.person)"
expect "Office reads the names of Registry" "Ann,Bob" "$(sql office 'SELECT GROUP_CONCAT("Name" ORDER BY 1) FROM "registry.name"')"
