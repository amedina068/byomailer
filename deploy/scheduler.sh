#!/bin/sh
# Starts `php artisan schedule:run` at the start of each minute.
#
# The Docker image and Supervisor run this loop. `php artisan schedule:work`
# does the same work, but it keeps one more PHP process in memory all the time.
#
# Usage: sh deploy/scheduler.sh [php]
#   php   The PHP command. The default is "php".
#
# Each run starts in the background, as with schedule:work. A slow run does not
# delay the next minute, and a failed run does not stop the loop.
#
# SIGTERM stops the loop at once. It does not stop a run that is in progress.
php="${1:-php}"
cd "$(dirname "$0")/.." || exit 1

last_minute=""
while :; do
    sleep "$((60 - $(date +%s) % 60))"

    # If the clock moves back, the sleep can end in the same minute again.
    minute="$(($(date +%s) / 60))"
    if [ "$minute" != "$last_minute" ]; then
        last_minute="$minute"
        "$php" artisan schedule:run &
    fi
done
