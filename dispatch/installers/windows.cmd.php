<?php defined( 'ABSPATH' ) || exit; ?>
@echo off
rem Dispatch setup for this computer. The same file for everyone: it holds no key, and asks for yours (made on your
rem Dispatch home) when it runs.
rem   Double-click it to set up Dispatch for this Windows account (again, to repair it, or to remove it).
rem   From a command prompt: this-file.cmd check   (says what it would do and changes nothing)
rem                          this-file.cmd repair  (sets everything up again)
rem                          this-file.cmd remove  (takes Dispatch off this Windows account)
rem                          this-file.cmd repair rest     (also measures check-ins made over REST from Bash; the
rem                          token hook then starts on every Bash call) and this-file.cmd repair no-rest (stops that)
rem                          this-file.cmd repair quiet  (asks nothing, for an agent or a script: it keeps the key
rem                          this account has when Dispatch still takes it, else uses DISPATCH_KEY from the
rem                          environment; with neither it stops and changes nothing. Exit code 0 when it's set up.)
rem This is the plain script. The installer on your Dispatch home (dispatch-setup.exe) runs the same steps in a
rem setup wizard, with no command prompt.
rem These first lines start PowerShell on the part below, so no PowerShell setting needs changing.
setlocal
for %%v in (GUI KEYFILE PYTHON RESULT LOG MODE REST QUIET) do set "DISPATCH_SETUP_%%v="
set "DISPATCH_SETUP_FILE=%~f0"
:words
if "%~1"=="" goto run
if /i "%~1"=="quiet" (set "DISPATCH_SETUP_QUIET=1") else if /i "%~1"=="rest" (set "DISPATCH_SETUP_REST=rest") else if /i "%~1"=="no-rest" (set "DISPATCH_SETUP_REST=no-rest") else set "DISPATCH_SETUP_MODE=%~1"
shift
goto words
:run
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$t = [IO.File]::ReadAllText($env:DISPATCH_SETUP_FILE, [Text.Encoding]::UTF8); Invoke-Expression $t.Substring($t.IndexOf('##POWER' + 'SHELL##'))"
set "DISPATCH_SETUP_EXIT=%ERRORLEVEL%"
echo.
if not defined DISPATCH_SETUP_MODE if not defined DISPATCH_SETUP_QUIET pause
exit /b %DISPATCH_SETUP_EXIT%
##POWERSHELL##
