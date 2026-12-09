@echo off
set "MYSQL=C:\xampp\mysql\bin"
set "CONFIG=C:\xampp\mysql\data_ezra\my.ini"
"%MYSQL%\mysqladmin.exe" --host=127.0.0.1 --port=3308 --user=root ping >nul 2>&1
if %errorlevel%==0 (
  echo Ezra project MySQL is already running on 127.0.0.1:3308.
  exit /b 0
)
start "Ezra Project MySQL" /min "%MYSQL%\mysqld.exe" --defaults-file="%CONFIG%" --console
 echo Starting isolated MySQL. Wait a few seconds before opening the project.
