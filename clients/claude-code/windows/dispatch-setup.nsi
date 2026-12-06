; The Windows installer, dispatch-setup.exe (DSP-80): a setup wizard with no command prompt at any point. It asks
; its questions on its own pages (the key, checked with Dispatch before Next goes on; Python, only when it's missing),
; then runs the same PowerShell steps as the plain script (dispatch/installers/windows-steps.ps1.php) with no
; window, showing each step on its progress page, and ends with Ready or exactly what's wrong.
;
; Built by bin/build-installer windows <site>, never by hand: it fills the steps in for the site and passes
;   SITE       the site's address (no quotes or spaces; the build checks)
;   STEPS      the filled-in steps (dispatch-setup.ps1), carried inside the installer and the uninstaller
;   OUTFILE    where the .exe goes
;   VERSION    a.b.c.d, and VERSION_TEXT, shown in Settings > Apps
; It holds no key: the same file for everyone.
;
; Per user: no administrator prompt. It registers itself under HKCU so it shows in Settings > Apps with Uninstall
; (which undoes the setup the way the plain script's "remove" does), and adds "Repair Dispatch setup" to the Start
; menu (this installer again, kept in %LOCALAPPDATA%\Programs\Dispatch Setup).
;
; Asking nothing, for an agent or a script (DSP-124):
;   /S [/PYTHON=yes] [/LOG=<file>]   no pages and no window: the key this account has is kept while Dispatch still
;       takes it, else DISPATCH_KEY from the environment is used, checked first. Exit code 0 ready, 1 anything else
;       (/LOG gets every message, and says why).
; For testing only (these are not for people):
;   /KEYFILE=<file>   with /S, the key is read from the file (left as it is).
;   /SANDBOX=<folder>   every change goes into the folder: the home folder is <folder>\home, the user environment
;       variables are <folder>\user-env.json, the Start menu is <folder>\start-menu, the program folder is
;       <folder>\programs, and the Settings > Apps entry is <folder>\uninstall-entry.ini. The uninstaller it leaves
;       there knows it's a sandbox (sandbox.ini beside it), so it never touches the real account.

!ifndef SITE | STEPS | OUTFILE | VERSION | VERSION_TEXT
	!error "Build this with bin/build-installer windows <site>."
!endif

Unicode true
ManifestDPIAware true
RequestExecutionLevel user
SetCompressor /SOLID lzma
Name "Dispatch"
Caption "Dispatch setup"
UninstallCaption "Remove Dispatch"
BrandingText "Dispatch"
OutFile "${OUTFILE}"
InstallDir "$LOCALAPPDATA\Programs\Dispatch Setup"
ShowInstDetails show
ShowUninstDetails show

VIProductVersion "${VERSION}"
VIAddVersionKey /LANG=1033 "ProductName" "Dispatch setup"
VIAddVersionKey /LANG=1033 "FileDescription" "Dispatch setup"
VIAddVersionKey /LANG=1033 "FileVersion" "${VERSION_TEXT}"
VIAddVersionKey /LANG=1033 "ProductVersion" "${VERSION_TEXT}"
VIAddVersionKey /LANG=1033 "CompanyName" "Dispatch"
VIAddVersionKey /LANG=1033 "LegalCopyright" "Dispatch"

!include MUI2.nsh
!include nsDialogs.nsh
!include LogicLib.nsh
!include FileFunc.nsh

!define HOME_PAGE "${SITE}/wp-admin/admin.php?page=dispatch"
!define UNINSTALL_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\DispatchSetup"
!define SHORTCUT "Repair Dispatch setup.lnk"
!define SETUP_COPY "Dispatch Setup.exe"

Var Sandbox        ; the test sandbox folder, or empty
Var HomeDir        ; the account's home folder (or the sandbox's)
Var MenuDir      ; where the Repair shortcut goes
Var PowerShell     ; Windows PowerShell 5.1, 64-bit where Windows is
Var Already        ; 1: Dispatch is already set up here (this run repairs it)
Var HasKey         ; 1: this account already has a key, so the key box may be left empty
Var Key            ; the key pasted on the key page; written only to the private key file, then forgotten
Var KeyArg         ; /KEYFILE= (testing)
Var LogArg         ; /LOG= (testing)
Var PythonChoice   ; yes: install Python with winget
Var Status         ; from the steps' result: looked, badkey, nokey, ready, failed, removed
Var ResultText     ; the message the steps ended with
Var KeyOk          ; look: ok or bad
Var Claude         ; look: Claude Code's path, or empty
Var Python         ; look: python.exe, or empty
Var Winget         ; look: yes or no
Var Computer       ; what Dispatch calls this computer
Var KeyBox
Var KeyBusy
Var KeyMsg
Var PyYes
Var WelcomeText
Var FinishTitle
Var FinishText

; ---------------------------------------------------------------------------------------------------------------
; Shared by the installer and the uninstaller.

!macro SetEnv NAME VALUE
	System::Call 'kernel32::SetEnvironmentVariable(t "${NAME}", t "${VALUE}")'
!macroend
!macro ClearEnv NAME
	System::Call 'kernel32::SetEnvironmentVariable(t "${NAME}", p 0)'
!macroend

!macro SHARED un
; Where things are, for the account or the sandbox, and the variables every run of the steps gets.
Function ${un}Prepare
	${If} ${FileExists} "$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe"
		StrCpy $PowerShell "$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe"
	${Else}
		StrCpy $PowerShell "$SYSDIR\WindowsPowerShell\v1.0\powershell.exe"
	${EndIf}
	${If} $Sandbox != ""
		StrCpy $HomeDir "$Sandbox\home"
		CreateDirectory $HomeDir
		StrCpy $MenuDir "$Sandbox\start-menu"
		!insertmacro SetEnv USERPROFILE $HomeDir
		!insertmacro SetEnv HOME $HomeDir
		!insertmacro SetEnv DISPATCH_SETUP_SANDBOX $Sandbox
	${Else}
		StrCpy $HomeDir $PROFILE
		StrCpy $MenuDir $SMPROGRAMS
		!insertmacro ClearEnv DISPATCH_SETUP_SANDBOX
	${EndIf}
	!insertmacro SetEnv DISPATCH_SETUP_GUI 1
	!insertmacro ClearEnv DISPATCH_SETUP_KEYFILE
	!insertmacro ClearEnv DISPATCH_SETUP_LOG
	!insertmacro ClearEnv DISPATCH_SETUP_QUIET
	!insertmacro SetEnv DISPATCH_SETUP_RESULT "$PLUGINSDIR\result.txt"
FunctionEnd

; Reads the steps' result file: name=value lines, the message as one text= line per line.
Function ${un}ReadResult
	StrCpy $Status ""
	StrCpy $ResultText ""
	StrCpy $KeyOk ""
	StrCpy $Claude ""
	StrCpy $Python ""
	StrCpy $Winget ""
	ClearErrors
	FileOpen $R0 "$PLUGINSDIR\result.txt" r
	IfErrors done
	next:
		ClearErrors
		FileReadUTF16LE $R0 $R1
		IfErrors close
		trim:
			StrCpy $R2 $R1 1 -1
			${If} $R2 == "$\r"
			${OrIf} $R2 == "$\n"
				StrCpy $R1 $R1 -1
				Goto trim
			${EndIf}
		StrCpy $R2 $R1 5
		StrCpy $R3 $R1 "" 5
		${If} $R2 == "text="
			${If} $ResultText == ""
				StrCpy $ResultText $R3
			${Else}
				StrCpy $ResultText "$ResultText$\r$\n$R3"
			${EndIf}
			Goto next
		${EndIf}
		StrCpy $R2 $R1 7
		StrCpy $R3 $R1 "" 7
		${If} $R2 == "status="
			StrCpy $Status $R3
		${ElseIf} $R2 == "claude="
			StrCpy $Claude $R3
		${ElseIf} $R2 == "python="
			StrCpy $Python $R3
		${ElseIf} $R2 == "winget="
			StrCpy $Winget $R3
		${EndIf}
		StrCpy $R2 $R1 4
		StrCpy $R3 $R1 "" 4
		${If} $R2 == "key="
			StrCpy $KeyOk $R3
		${EndIf}
		StrCpy $R2 $R1 9
		StrCpy $R3 $R1 "" 9
		${If} $R2 == "computer="
			StrCpy $Computer $R3
		${EndIf}
		Goto next
	close:
		FileClose $R0
	done:
	Delete "$PLUGINSDIR\result.txt"
FunctionEnd
!macroend
!insertmacro SHARED ""
!insertmacro SHARED "un."

; Runs the steps hidden (nsExec: no window), in mode $0. $1 is "log" to show each line on the progress page, or a
; timeout in milliseconds. Leaves the exit code (or error/timeout) in $0 and the result in the variables above.
!macro RunSteps un
Function ${un}RunSteps
	!insertmacro SetEnv DISPATCH_SETUP_MODE $0
	Delete "$PLUGINSDIR\result.txt"
	${If} $1 == "log"
		nsExec::ExecToLog '"$PowerShell" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$PLUGINSDIR\dispatch-setup.ps1"'
	${Else}
		nsExec::Exec /TIMEOUT=$1 '"$PowerShell" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "$PLUGINSDIR\dispatch-setup.ps1"'
	${EndIf}
	Pop $0
	Call ${un}ReadResult
	${If} $Status == ""
		StrCpy $ResultText "The setup steps didn't run (PowerShell: $0). Run this again; if it happens again, tell the person who runs your Dispatch."
	${EndIf}
FunctionEnd
!macroend
!insertmacro RunSteps ""
!insertmacro RunSteps "un."

; ---------------------------------------------------------------------------------------------------------------
; The installer's pages.

!define MUI_ABORTWARNING
!define MUI_ABORTWARNING_TEXT "Stop setting up Dispatch? Nothing has been changed yet."
!define MUI_WELCOMEPAGE_TITLE "Set up Dispatch on this computer"
!define MUI_WELCOMEPAGE_TEXT "$WelcomeText"
!insertmacro MUI_PAGE_WELCOME
Page custom KeyPage KeyPageLeave
Page custom PythonPage PythonPageLeave
!define MUI_PAGE_HEADER_TEXT "Setting up Dispatch"
!define MUI_PAGE_HEADER_SUBTEXT "Each step is listed below as it happens. No window opens."
!define MUI_INSTFILESPAGE_FINISHHEADER_TEXT "Finished"
!define MUI_INSTFILESPAGE_FINISHHEADER_SUBTEXT "Press Next to see the result."
!define MUI_FINISHPAGE_NOAUTOCLOSE
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_TITLE "$FinishTitle"
!define MUI_FINISHPAGE_TITLE_3LINES
!define MUI_FINISHPAGE_TEXT "$FinishText"
!define MUI_FINISHPAGE_TEXT_LARGE
!insertmacro MUI_PAGE_FINISH

!define MUI_UNCONFIRMPAGE_TEXT_TOP "This takes Dispatch off this Windows account: Claude Code's dispatch server, the Dispatch skill, the token hook and the saved key. Claude Code itself and Python stay."
!insertmacro MUI_UNPAGE_CONFIRM
!define MUI_PAGE_HEADER_TEXT "Removing Dispatch"
!define MUI_PAGE_HEADER_SUBTEXT "Each step is listed below as it happens. No window opens."
!define MUI_UNFINISHPAGE_NOAUTOCLOSE
!insertmacro MUI_UNPAGE_INSTFILES
!define MUI_FINISHPAGE_TITLE "$FinishTitle"
!define MUI_FINISHPAGE_TITLE_3LINES
!define MUI_FINISHPAGE_TEXT "$FinishText"
!define MUI_FINISHPAGE_TEXT_LARGE
!insertmacro MUI_UNPAGE_FINISH

!insertmacro MUI_LANGUAGE "English"

Function .onInit
	${GetParameters} $R0
	ClearErrors
	${GetOptions} $R0 "/SANDBOX=" $Sandbox
	ClearErrors
	${GetOptions} $R0 "/KEYFILE=" $KeyArg
	ClearErrors
	${GetOptions} $R0 "/PYTHON=" $PythonChoice
	ClearErrors
	${GetOptions} $R0 "/LOG=" $LogArg
	ClearErrors
	InitPluginsDir
	File "/oname=$PLUGINSDIR\dispatch-setup.ps1" "${STEPS}"
	Call Prepare
	${If} $Sandbox != ""
		StrCpy $INSTDIR "$Sandbox\programs\Dispatch Setup"
	${EndIf}

	; Set up already? Then this run repairs it.
	StrCpy $Already 0
	StrCpy $HasKey 0
	${If} ${FileExists} "$HomeDir\.config\dispatch\windows-setup.json"
	${OrIf} ${FileExists} "$HomeDir\.claude\skills\dispatch\SKILL.md"
		StrCpy $Already 1
	${EndIf}
	${If} $Sandbox == ""
		ReadRegStr $R1 HKCU "Environment" "DISPATCH_KEY"
		${If} $R1 != ""
			StrCpy $HasKey 1
		${EndIf}
		StrCpy $R1 ""
	${ElseIf} ${FileExists} "$Sandbox\user-env.json"
		StrCpy $HasKey 1
	${EndIf}
	${If} $HasKey == 1
		StrCpy $Already 1
	${EndIf}

	StrCpy $WelcomeText "This connects Claude Code on this Windows account to Dispatch: it saves your Dispatch key, adds Dispatch to Claude Code (and so to the Claude app's Code tab), and installs the Dispatch skill and the token counter.$\r$\n$\r$\nHave the key you made for this computer on your Dispatch home ready to paste. Nothing here needs an administrator."
	${If} $Already == 1
		StrCpy $WelcomeText "Dispatch is already set up for this Windows account, so this repairs it: every step is done again, and you can keep the key it has.$\r$\n$\r$\n$WelcomeText"
	${EndIf}
FunctionEnd

Function OpenHome
	ExecShell "open" "${HOME_PAGE}"
FunctionEnd

Function KeyPage
	!insertmacro MUI_HEADER_TEXT "Your Dispatch key" "Paste the key you made for this computer."
	nsDialogs::Create 1018
	Pop $R0
	${If} $R0 == error
		Abort
	${EndIf}
	${NSD_CreateLabel} 0 0 100% 30u "Get it from your Dispatch home: name this computer under $\"Make a key for the computer$\", press Create key, then press Copy. Paste it below with Ctrl+V. It shows as dots."
	Pop $R0
	${NSD_CreateLink} 0 32u 100% 11u "Open your Dispatch home"
	Pop $R0
	${NSD_OnClick} $R0 OpenHome
	${If} $HasKey == 1
		${NSD_CreateLabel} 0 48u 100% 20u "This Windows account already has a Dispatch key. Leave the box empty to keep it, or paste a new one."
		Pop $R0
	${EndIf}
	${NSD_CreateLabel} 0 70u 100% 10u "Your key:"
	Pop $R0
	${NSD_CreatePassword} 0 81u 100% 13u $Key
	Pop $KeyBox
	${NSD_CreateLabel} 0 100u 100% 10u ""
	Pop $KeyBusy
	${NSD_CreateLabel} 0 112u 100% 30u ""
	Pop $KeyMsg
	SetCtlColors $KeyMsg 0xB00000 transparent
	${NSD_SetFocus} $KeyBox
	nsDialogs::Show
FunctionEnd

; Writes the key to a file only this account can open (a folder with every inherited permission taken off and only
; the owner allowed), and tells the steps where it is. They read it and delete it at once; this deletes it too.
Function WriteKeyFile
	!insertmacro ClearEnv DISPATCH_SETUP_KEYFILE
	${If} $Key == ""
		Return
	${EndIf}
	CreateDirectory "$PLUGINSDIR\k"
	nsExec::Exec '"$SYSDIR\icacls.exe" "$PLUGINSDIR\k" /inheritance:r /grant:r *S-1-3-4:(OI)(CI)F'
	Pop $R0
	${If} $R0 != 0
		SetErrors
		Return
	${EndIf}
	ClearErrors
	FileOpen $R0 "$PLUGINSDIR\k\key" w
	IfErrors 0 +2
		Return
	FileWrite $R0 $Key
	FileClose $R0
	!insertmacro SetEnv DISPATCH_SETUP_KEYFILE "$PLUGINSDIR\k\key"
FunctionEnd

Function ForgetKeyFile
	Delete "$PLUGINSDIR\k\key"
	RMDir "$PLUGINSDIR\k"
	!insertmacro ClearEnv DISPATCH_SETUP_KEYFILE
FunctionEnd

; Next on the key page: Dispatch checks the key (or the one this account has) before going on.
Function KeyPageLeave
	${NSD_GetText} $KeyBox $Key
	${NSD_SetText} $KeyMsg ""
	${If} $Key == ""
	${AndIf} $HasKey != 1
		${NSD_SetText} $KeyMsg "Paste your key first. No key yet? Open your Dispatch home, make one, and press Copy."
		Abort
	${EndIf}
	${NSD_SetText} $KeyBusy "Checking with Dispatch..."
	GetDlgItem $R5 $HWNDPARENT 1
	EnableWindow $R5 0
	ClearErrors
	Call WriteKeyFile
	${If} ${Errors}
		Call ForgetKeyFile
		EnableWindow $R5 1
		${NSD_SetText} $KeyBusy ""
		${NSD_SetText} $KeyMsg "Couldn't make a private place for the key in this account's temporary folder. Run this again; if it happens again, tell the person who runs your Dispatch."
		Abort
	${EndIf}
	StrCpy $0 "look"
	StrCpy $1 120000
	Call RunSteps
	Call ForgetKeyFile
	EnableWindow $R5 1
	${NSD_SetText} $KeyBusy ""
	${If} $KeyOk != "ok"
		${NSD_SetText} $KeyMsg $ResultText
		Abort
	${EndIf}
FunctionEnd

; Only when Python 3 is missing: install it, or carry on without the token counter. (Without the claude command the
; setup goes on too, for the Claude app's Code tab: DSP-91.)
Function PythonPage
	StrCpy $PythonChoice "no"
	${If} $Python != ""
		Abort
	${EndIf}
	!insertmacro MUI_HEADER_TEXT "Python 3" "Dispatch uses Python to count the tokens each story takes."
	nsDialogs::Create 1018
	Pop $R0
	${If} $Winget == "yes"
		${NSD_CreateLabel} 0 0 100% 40u "Python 3 isn't installed on this computer. Dispatch uses it to count the tokens each story takes; everything else works without it.$\r$\n$\r$\nInstall Python 3 now? It comes from Microsoft's winget, for this Windows account only, with no window. It can take a few minutes."
		Pop $R0
		${NSD_CreateRadioButton} 0 48u 100% 12u "Yes, install Python 3 (recommended)"
		Pop $PyYes
		${NSD_CreateRadioButton} 0 62u 100% 12u "No, carry on without it"
		Pop $R0
		${NSD_Check} $PyYes
	${Else}
		StrCpy $PyYes ""
		${NSD_CreateLabel} 0 0 100% 60u "Python 3 isn't installed on this computer, and Windows' winget isn't here to install it. Dispatch uses Python to count the tokens each story takes; everything else works without it.$\r$\n$\r$\nYou can install Python later from python.org, then run $\"Repair Dispatch setup$\" from the Start menu."
		Pop $R0
	${EndIf}
	nsDialogs::Show
FunctionEnd

Function PythonPageLeave
	StrCpy $PythonChoice "no"
	${If} $PyYes != ""
		${NSD_GetState} $PyYes $R0
		${If} $R0 == ${BST_CHECKED}
			StrCpy $PythonChoice "yes"
		${EndIf}
	${EndIf}
FunctionEnd

; Settings > Apps, the Start menu's Repair, and the uninstaller (or, in a sandbox, files standing in for them).
Function Register
	CreateDirectory $INSTDIR
	WriteUninstaller "$INSTDIR\Uninstall.exe"
	${If} "$EXEPATH" != "$INSTDIR\${SETUP_COPY}"
		CopyFiles /SILENT "$EXEPATH" "$INSTDIR\${SETUP_COPY}"
	${EndIf}
	CreateDirectory $MenuDir
	CreateShortCut "$MenuDir\${SHORTCUT}" "$INSTDIR\${SETUP_COPY}" "" "$INSTDIR\${SETUP_COPY}" 0 SW_SHOWNORMAL "" "Set up Dispatch again for this Windows account"
	${If} $Sandbox != ""
		WriteINIStr "$INSTDIR\sandbox.ini" "sandbox" "dir" $Sandbox
		StrCpy $R9 "$Sandbox\uninstall-entry.ini"
		WriteINIStr $R9 "DispatchSetup" "DisplayName" "Dispatch for Claude Code"
		WriteINIStr $R9 "DispatchSetup" "UninstallString" '"$INSTDIR\Uninstall.exe"'
		WriteINIStr $R9 "DispatchSetup" "DisplayVersion" "${VERSION_TEXT}"
		Return
	${EndIf}
	WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayName" "Dispatch for Claude Code"
	WriteRegStr HKCU "${UNINSTALL_KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
	WriteRegStr HKCU "${UNINSTALL_KEY}" "QuietUninstallString" '"$INSTDIR\Uninstall.exe" /S'
	WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayIcon" "$INSTDIR\Uninstall.exe"
	WriteRegStr HKCU "${UNINSTALL_KEY}" "DisplayVersion" "${VERSION_TEXT}"
	WriteRegStr HKCU "${UNINSTALL_KEY}" "Publisher" "Dispatch"
	WriteRegStr HKCU "${UNINSTALL_KEY}" "InstallLocation" "$INSTDIR"
	WriteRegStr HKCU "${UNINSTALL_KEY}" "URLInfoAbout" "${HOME_PAGE}"
	WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoModify" 1
	WriteRegDWORD HKCU "${UNINSTALL_KEY}" "NoRepair" 1
	WriteRegDWORD HKCU "${UNINSTALL_KEY}" "EstimatedSize" 400
FunctionEnd

Section "-Dispatch"
	; Testing without pages: the key from /KEYFILE (none: keep this account's), Python from /PYTHON.
	${If} ${Silent}
		!insertmacro SetEnv DISPATCH_SETUP_QUIET 1
		StrCpy $Key ""
		${If} $KeyArg != ""
			ClearErrors
			FileOpen $R0 $KeyArg r
			${IfNot} ${Errors}
				FileRead $R0 $Key
				FileClose $R0
			${EndIf}
		${EndIf}
		${If} $LogArg != ""
			!insertmacro SetEnv DISPATCH_SETUP_LOG $LogArg
		${EndIf}
	${EndIf}
	${If} $PythonChoice == "yes"
		!insertmacro SetEnv DISPATCH_SETUP_PYTHON "yes"
	${Else}
		!insertmacro SetEnv DISPATCH_SETUP_PYTHON "no"
	${EndIf}

	ClearErrors
	Call WriteKeyFile
	${If} ${Errors}
		Call ForgetKeyFile
		StrCpy $Key ""
		StrCpy $Status "failed"
		StrCpy $ResultText "Couldn't make a private place for the key in this account's temporary folder. Nothing was changed. Run this again; if it happens again, tell the person who runs your Dispatch."
		DetailPrint $ResultText
	${Else}
		StrCpy $0 "install"
		StrCpy $1 "log"
		Call RunSteps
		Call ForgetKeyFile
		StrCpy $Key ""
	${EndIf}

	${If} $Status == "ready"
	${OrIf} $Status == "failed"
		Call Register
	${EndIf}

	${If} $Status == "ready"
		StrCpy $FinishTitle "Dispatch is ready"
		StrCpy $FinishText "$ResultText$\r$\n$\r$\nTo repair it later, open the Start menu and choose Repair Dispatch setup. To take it off, use Settings > Apps > Dispatch for Claude Code > Uninstall."
		SetErrorLevel 0
	${Else}
		StrCpy $FinishTitle "Dispatch isn't ready yet"
		StrCpy $FinishText $ResultText
		SetErrorLevel 1
	${EndIf}
SectionEnd

; ---------------------------------------------------------------------------------------------------------------
; The uninstaller.

Function un.onInit
	InitPluginsDir
	; Left in a sandbox by a test run: it stays in the sandbox.
	StrCpy $Sandbox ""
	${If} ${FileExists} "$INSTDIR\sandbox.ini"
		ReadINIStr $Sandbox "$INSTDIR\sandbox.ini" "sandbox" "dir"
	${EndIf}
	Call un.Prepare
FunctionEnd

Section "Uninstall"
	File "/oname=$PLUGINSDIR\dispatch-setup.ps1" "${STEPS}"
	StrCpy $0 "remove"
	StrCpy $1 "log"
	Call un.RunSteps
	${If} $Status == "removed"
		Delete "$MenuDir\${SHORTCUT}"
		${If} $Sandbox != ""
			Delete "$Sandbox\uninstall-entry.ini"
		${Else}
			DeleteRegKey HKCU "${UNINSTALL_KEY}"
		${EndIf}
		Delete "$INSTDIR\${SETUP_COPY}"
		Delete "$INSTDIR\sandbox.ini"
		Delete "$INSTDIR\Uninstall.exe"
		RMDir "$INSTDIR"
		StrCpy $FinishTitle "Dispatch is off this Windows account"
		StrCpy $FinishText $ResultText
		SetErrorLevel 0
	${Else}
		StrCpy $FinishTitle "Dispatch wasn't fully removed"
		StrCpy $FinishText "$ResultText$\r$\n$\r$\nIt's still listed in Settings > Apps, so you can try again."
		SetErrorLevel 1
	${EndIf}
SectionEnd
