# Two front-ends on two back-ends: the desk of the clerks talks to Registry, the board of the managers to Office.
# A front-end offers the interfaces of its back-end for its roles, and the interfaces without FOR.
# Clerk and Manager are Staff, so the interface for Staff is for a clerk as well.

routes_of() { bundle "$1" | grep -oE "[\"']/(people|census|staffroom|notes|prototypecontext-[a-z]+)[\"']" | tr -d "\"'" | sort -u | paste -sd, -; }
expect "the desk offers the interfaces of Registry for a clerk" "/people,/staffroom" "$(routes_of desk)"
expect "the board offers the interfaces of Office for a manager" "/notes" "$(routes_of board)"

# Every back-end has a database user of its own (db-init/01-grants.sh): Office reads Registry and writes only its own database.
as() { compose exec -T db mariadb -u"$1" -pampersand -N -B -e "$2" </dev/null >/dev/null 2>&1 && echo allowed || echo refused; }
registry_db="$(jq -r '.contexts[] | select(.service == "registry") | .defaultDatabase' "$out/system.json")"
office_db="$(jq -r '.contexts[] | select(.service == "office") | .defaultDatabase' "$out/system.json")"
expect "the user of Office reads the database of Registry" "allowed" "$(as office "SELECT COUNT(*) FROM \`$registry_db\`.\`person\`")"
expect "the user of Office cannot write the database of Registry" "refused" "$(as office "DELETE FROM \`$registry_db\`.\`person\`")"
# A user without any right on a database cannot open it; the administrator can, so the check can fail.
expect "the administrator opens the database of Office" "allowed" "$(compose exec -T db mariadb -uroot -pampersand -e "USE \`$office_db\`" </dev/null >/dev/null 2>&1 && echo allowed || echo refused)"
expect "the user of Registry cannot open the database of Office" "refused" "$(as registry "USE \`$office_db\`")"
