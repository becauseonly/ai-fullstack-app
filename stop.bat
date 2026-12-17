@echo off
echo ============================================
echo  Stop local development servers (ports 8000 / 5000)
echo  For local development use only.
echo ============================================
echo.

for /f "tokens=5" %%a in ('netstat -ano -p tcp ^| findstr ":8000 " ^| findstr "LISTENING"') do (
    echo Stopping PID %%a on port 8000 ...
    taskkill /F /T /PID %%a >nul 2>&1
)

for /f "tokens=5" %%a in ('netstat -ano -p tcp ^| findstr ":5000 " ^| findstr "LISTENING"') do (
    echo Stopping PID %%a on port 5000 ...
    taskkill /F /T /PID %%a >nul 2>&1
)

echo Done.
pause
