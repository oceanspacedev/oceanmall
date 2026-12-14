#!/usr/bin/env bash
# Prepare the Android emulator for the Maestro flows in this folder.
#
#   mobile/.maestro/prepare.sh [--fresh]
#
# - Forwards the backend (8140) and Metro (8081) ports, so the app can use http://127.0.0.1:8140/api/v1
#   (APP_URL of the QA backend) and the debug build loads its bundle through adb reverse.
# - --fresh clears the app's data (same state as a new install: intro shown, no account, no guest cart)
#   and writes the debug build's Metro host again, which `pm clear` removes.
#
# A USB phone in the `unauthorized` state makes Maestro's device listing throw ("device unauthorized")
# and Maestro then reports no device. Restart adb without USB if that happens:
#   adb kill-server && ADB_USB=0 adb start-server
set -euo pipefail

adb="${ANDROID_HOME:-$HOME/Library/Android/sdk}/platform-tools/adb"
serial="${ANDROID_SERIAL:-emulator-5554}"
app=id.oceanmall.app

"$adb" -s "$serial" reverse tcp:8140 tcp:8140 >/dev/null
"$adb" -s "$serial" reverse tcp:8081 tcp:8081 >/dev/null

if [ "${1:-}" = "--fresh" ]; then
    "$adb" -s "$serial" shell pm clear "$app" >/dev/null
fi

# Debug builds only: point the bundle loader at Metro through adb reverse.
"$adb" -s "$serial" shell "run-as $app sh -c 'mkdir -p shared_prefs && printf \"%s\" \"<?xml version=\\\"1.0\\\" encoding=\\\"utf-8\\\" standalone=\\\"yes\\\" ?><map><string name=\\\"debug_http_host\\\">127.0.0.1:8081</string></map>\" > shared_prefs/${app}_preferences.xml'" 2>/dev/null || true
echo "emulator $serial ready for $app"
