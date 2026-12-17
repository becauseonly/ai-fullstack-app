@echo off
setlocal
set "ROOT=%~dp0"

netstat -ano -p tcp | findstr ":8000 " | findstr "LISTENING" >nul
if not errorlevel 1 echo [WARN] Port 8000 is already in use. Run stop.bat first if needed.
netstat -ano -p tcp | findstr ":5000 " | findstr "LISTENING" >nul
if not errorlevel 1 echo [WARN] Port 5000 is already in use. Run stop.bat first if needed.

if not exist "%ROOT%backend-python\.env" (
    echo [WARN] backend-python\.env was not found.
    echo [WARN] Copy backend-python\.env.example to backend-python\.env and set DEEPSEEK_API_KEY.
)

echo Starting PHP backend at http://127.0.0.1:8000 ...
start "AI-KB PHP :8000" /D "%ROOT%backend-php" cmd /k "php -d upload_max_filesize=20M -d post_max_size=25M -S 127.0.0.1:8000"

echo Starting Python AI backend at http://127.0.0.1:5000 ...
start "AI-KB Python :5000" /D "%ROOT%backend-python" cmd /k "python app.py"

echo.
echo Frontend: open frontend\index.html with VS Code Live Server (port 5500).
echo URL: http://127.0.0.1:5500/frontend/index.html
echo Demo account: demo / 123456
echo Health checks:
echo   PHP:    http://127.0.0.1:8000/api.php?action=ping
echo   Python: http://127.0.0.1:5000/api/health
echo.
pause
