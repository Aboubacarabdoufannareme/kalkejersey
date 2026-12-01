@echo off
REM ============================================================
REM  KalkeJersey database backup (Windows / XAMPP)
REM
REM  Creates a timestamped mysqldump of kalkejersey_db into
REM  C:\xampp\backups\, verifies the file exists, is non-empty,
REM  and starts with a readable SQL header. Keeps the newest
REM  KEEP_BACKUPS dumps and never deletes the single newest file
REM  if it is the only one present.
REM
REM  Usage:   database\backup_db.bat
REM  Output:  kalkejersey_full_YYYYMMDD_HHMMSS.sql
REM ============================================================
setlocal EnableDelayedExpansion

set "DB_NAME=kalkejersey_db"
set "DB_USER=root"
set "DB_PASS="
set "BACKUP_DIR=C:\xampp\backups"
set "MYSQLDUMP=C:\xampp\mysql\bin\mysqldump.exe"
set "MYSQL=C:\xampp\mysql\bin\mysql.exe"
set "KEEP_BACKUPS=14"

if not exist "%BACKUP_DIR%" mkdir "%BACKUP_DIR%"

for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmmss"') do set "TS=%%i"
set "DUMP=%BACKUP_DIR%\kalkejersey_full_%TS%.sql"

echo [1/4] Dumping %DB_NAME% -^> %DUMP%
"%MYSQLDUMP%" -u %DB_USER% %DB_PASS% --single-transaction --routines --triggers %DB_NAME% > "%DUMP%"
if errorlevel 1 (
    echo ERROR: mysqldump failed. Backup NOT created.
    exit /b 1
)

echo [2/4] Verifying file exists and is non-empty
for %%F in ("%DUMP%") do set "SIZE=%%~zF"
if not exist "%DUMP%" goto :fail_missing
if %SIZE% LSS 1024 goto :fail_small
echo        Size: %SIZE% bytes - OK

echo [3/4] Verifying dump is readable SQL
findstr /b /c:"--" "%DUMP%" >nul
if errorlevel 1 goto :fail_unreadable
echo        Header found - OK

echo [4/4] Pruning old backups (keeping newest %KEEP_BACKUPS%)
powershell -NoProfile -Command "$files = Get-ChildItem '%BACKUP_DIR%\kalkejersey_full_*.sql' | Sort-Object LastWriteTime -Descending; if ($files.Count -gt %KEEP_BACKUPS%) { $files | Select-Object -Skip %KEEP_BACKUPS% | Remove-Item -Force; Write-Host ('Pruned ' + ($files.Count - %KEEP_BACKUPS%) + ' old backup(s)') } else { Write-Host 'No pruning needed' }"

echo.
echo BACKUP OK: %DUMP%
exit /b 0

:fail_missing
echo ERROR: backup file missing after dump.
exit /b 1
:fail_small
echo ERROR: backup file suspiciously small (%SIZE% bytes).
exit /b 1
:fail_unreadable
echo ERROR: backup file does not look like a readable SQL dump.
exit /b 1
