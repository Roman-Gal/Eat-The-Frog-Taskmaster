#!/bin/sh
set -eu
app='/usr/home/RH-additional/apps/planner-service'
cd "$app/current"
exec /usr/bin/lockf -t 0 "$app/shared/var/planner-mail.lock" /usr/local/bin/php84 bin/console app:mail:deliver --env=prod --no-debug
