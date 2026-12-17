; Скрипт Inno Setup для сборки установщика «Семейный архив» (Windows)
; Перед компиляцией убедитесь, что папка C:\FamilyArchiveBuild\ содержит:
; - FamilyArchive.exe (переименованный phpdesktop-chrome.exe)
; - settings.json, favicon.ico, LICENSE, THIRD_PARTY_NOTICES.txt
; - папки php\, www\ (и при желании whisper\ с моделью ggml-small.bin)

#define MyAppName "Семейный архив"
#define MyAppVersion "1.3.0"
#define MyAppExeName "FamilyArchive.exe"
#define MyAppPublisher "@norgonik"
#define MyAppURL "https://github.com/norgonik/family-archive"
#define MyAppSupportURL "https://github.com/norgonik/family-archive/issues"
#define BuildSourceDir "C:\FamilyArchiveBuild"

[Setup]
AppId={{8F4B7E2C-9A3D-4C11-B5E2-FA110ARCHIVE}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
VersionInfoVersion={#MyAppVersion}.0
VersionInfoProductVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
AppPublisherURL={#MyAppURL}
AppSupportURL={#MyAppSupportURL}
DefaultDirName={autopf}\FamilyArchive
DefaultGroupName={#MyAppName}
DisableDirPage=no
UsePreviousAppDir=no
UsePreviousTasks=no
DisableProgramGroupPage=yes
LicenseFile={#BuildSourceDir}\LICENSE
InfoAfterFile={#BuildSourceDir}\THIRD_PARTY_NOTICES.txt
OutputDir={#BuildSourceDir}\installer_out
OutputBaseFilename=FamilyArchiveSetup
SetupIconFile={#BuildSourceDir}\favicon.ico
UninstallDisplayIcon={app}\{#MyAppExeName}
Compression=zip
SolidCompression=no
WizardStyle=modern
PrivilegesRequired=lowest

[Languages]
Name: "russian"; MessagesFile: "compiler:Languages\Russian.isl"

[Tasks]
Name: "portablemode"; Description: "Портативный режим для USB-флешки (хранить базу archive.db и папку uploads рядом с программой; папку на флешке укажите на предыдущем шаге)"; GroupDescription: "Режим хранения данных:"; Flags: unchecked
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"

[Files]
Source: "{#BuildSourceDir}\*"; DestDir: "{app}"; Excludes: "installer_out\*,*.db,backups\*,map_tiles\*,uploads\*,portable.txt,profiles.json,desktop_security.json"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; IconFilename: "{app}\favicon.ico"
Name: "{group}\Удалить {#MyAppName}"; Filename: "{uninstallexe}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\{#MyAppExeName}"; IconFilename: "{app}\favicon.ico"; Tasks: desktopicon

[Run]
Filename: "{app}\{#MyAppExeName}"; Description: "{cm:LaunchProgram,{#StringChange(MyAppName, '&', '&&')}}"; Flags: nowait postinstall skipifsilent

[Code]
procedure CurStepChanged(CurStep: TSetupStep);
var
  MarkerPath: String;
begin
  if CurStep = ssPostInstall then
  begin
    MarkerPath := ExpandConstant('{app}\portable.txt');
    if WizardIsTaskSelected('portablemode') then
    begin
      SaveStringToFile(MarkerPath, 'Portable mode enabled: data, uploads and backups are stored in this folder.' + #13#10, False);
    end;
  end;
end;
