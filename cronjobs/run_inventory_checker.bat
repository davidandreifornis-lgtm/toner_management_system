
@echo off
set "PHP_EXE=C:\Users\PROD_LAPTOP01\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.2_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe"
set "PHP_INI=C:\xampp\php\php.ini"
set "SCRIPT_DIR=%~dp0"

if not exist "%PHP_EXE%" (
  echo [%date% %time%] ERROR: php.exe not found at %PHP_EXE% >> "%SCRIPT_DIR%inventory_checker.log"
  exit /b 1
)

"%PHP_EXE%" -c "%PHP_INI%" "%SCRIPT_DIR%inventory_checker.php" %*
exit /b %ERRORLEVEL%
