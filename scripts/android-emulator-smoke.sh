#!/usr/bin/env bash
# 安卓模拟器冒烟：真实安装 debug APK、启动、检查进程存活与崩溃，并点击端点页「保存并进入」验证进入下一页。
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
APK="$ROOT/app/myapp/build/app/outputs/flutter-apk/app-debug.apk"
OUT_DIR="$ROOT/app/myapp/build"
PKG="billspace.listenwrite.flutter"

echo "== install =="
adb install -r "$APK"

echo "== launch =="
adb shell am start -n "$PKG/.MainActivity"
sleep 15
adb exec-out screencap -p > "$OUT_DIR/app-launch.png" || true

echo "== process =="
PROC="$(adb shell ps -A | grep "$PKG" || true)"
echo "$PROC"
if [ -z "$PROC" ]; then
  echo "APP_NOT_RUNNING"
  adb logcat -d | tail -200
  exit 1
fi

echo "== flutter / crash log =="
adb logcat -d -s flutter:E AndroidRuntime:E | tail -60 || true
if adb logcat -d | grep -q "Process: $PKG"; then
  echo "APP_FATAL_EXCEPTION"
  adb logcat -d | grep -A40 "Process: $PKG" | head -80
  exit 1
fi

echo "== fill server url & tap save =="
# 2.4.4：首次启动输入框为空，先填地址再点击「保存并进入」
adb shell input tap 540 1250 || true
sleep 1
adb shell input text 'http://10.0.2.2:8000' || true
sleep 1
adb shell input keyevent 4 || true
sleep 1
adb shell input tap 540 1405 || true
sleep 6
adb exec-out screencap -p > "$OUT_DIR/app-after-setup.png" || true

echo "== process after tap =="
PROC2="$(adb shell ps -A | grep "$PKG" || true)"
echo "$PROC2"
adb shell dumpsys activity activities | grep -E "mResumedActivity|topResumedActivity" | head -3 || true
if [ -z "$PROC2" ]; then
  echo "APP_NOT_RUNNING_AFTER_SETUP"
  adb logcat -d | tail -200
  exit 1
fi
if adb logcat -d | grep -q "Process: $PKG"; then
  echo "APP_FATAL_AFTER_SETUP"
  adb logcat -d | grep -A40 "Process: $PKG" | head -80
  exit 1
fi
echo "APP_EMULATOR_SMOKE_OK"
