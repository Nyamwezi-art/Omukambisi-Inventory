@echo off
"C:\xampp\mysql\bin\mysqladmin.exe" --host=127.0.0.1 --port=3308 --user=root shutdown
if %errorlevel%==0 (echo Ezra project MySQL stopped.) else (echo Ezra project MySQL was not running.)
pause
