@echo off
rem PRIMIS office attendance agent: run by Windows Task Scheduler every minute.
rem Change the PHP line if PHP is installed somewhere else (setup-agent.bat sets it for you).
cd /d "%~dp0"
set PHP=C:\php\php.exe
"%PHP%" "%~dp0primis-agent.php"
