@echo off
cd /d C:\laragon\www\rted_lra\mobile
REM The app uses https://retd.saraafrica.org as its fixed API host.
REM This script starts the Expo dev server and does not override the API host.
npx expo start --clear