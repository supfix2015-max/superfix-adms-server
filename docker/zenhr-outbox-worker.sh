#!/bin/sh
# AT2: stage new punches, optionally send one ZenHR bulk POST per cycle (15 punches, 30-second normal delay).
# ZENHR_ATTENDANCE_AUTO_SEND is an independent opt-in.
set -u
cd /var/www/html || exit 1

while :; do
    # Three independent steps. Each works on what is already stored, so a problem in one only makes the
    # next cycle later; it never keeps the others from running.
    wait=30

    # Original dbo.Attendance is authoritative. This reconciles only valid
    # staged punches, with an independent explicit opt-in and SQL INSERT-only
    # login. It NEVER updates/deletes existing original attendance.
    if [ "${LEGACY_SQLSRV_ATTENDANCE_PROMOTER_ENABLED:-false}" = "true" ]; then
        if ! /usr/local/bin/php artisan adms:attendance-promote --apply --limit=250; then
            echo "Original attendance promotion failed; check SQL permissions/clock mismatches." >&2
            wait=60
        fi
    fi

    if ! /usr/local/bin/php artisan adms:zenhr-outbox --apply --limit=500; then
        echo "ZenHR outbox staging failed; next attempt in the next cycle." >&2
        wait=60
    fi

    # Every invocation reads the durable states in SQL: uncertain and refused punches are settled one by one
    # (docs/zenhr-delivery-recovery.md) and never stop the others. A failure here only delays the next cycle.
    if [ "${ZENHR_ATTENDANCE_AUTO_SEND:-false}" = "true" ] &&
       [ "${ZENHR_ATTENDANCE_POST_ENABLED:-false}" = "true" ]; then
        if ! /usr/local/bin/php artisan adms:zenhr-auto-send --limit=15; then
            echo "ZenHR auto-send failed; next attempt in 120 seconds. Punches stay in the queue." >&2
            wait=120
        fi
    fi

    sleep "$wait"
done
