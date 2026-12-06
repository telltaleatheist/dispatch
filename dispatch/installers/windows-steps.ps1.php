<?php defined( 'ABSPATH' ) || exit; ?>
# Dispatch setup for a Windows account: the steps both Windows downloads run (DSP-57, DSP-80). The plain script
# (dispatch-setup.cmd) runs them in a PowerShell window and asks its questions there. The installer
# (dispatch-setup.exe, clients/claude-code/windows/dispatch-setup.nsi) runs them hidden, with no window, after asking its questions on its
# own pages; it sets DISPATCH_SETUP_GUI=1 and hands the answers over in these variables:
#   DISPATCH_SETUP_MODE     look (check the key, find Claude Code and Python, change nothing), install, remove
#   DISPATCH_SETUP_KEYFILE  a file holding the key pasted on its key page (in a folder only this account can open);
#                           read and deleted as soon as this starts. None: keep the key this account already has.
#   DISPATCH_SETUP_PYTHON   yes: install Python 3 with winget if it's missing
#   DISPATCH_SETUP_RESULT   a file for the outcome, as name=value lines (UTF-16): status=, text= (one per line) and
#                           what look found (key=, claude=, python=, winget=)
#   DISPATCH_SETUP_LOG      a file each message is also added to
#   DISPATCH_SETUP_QUIET    1: ask nothing (DSP-124), for the installer's /S and the plain script's quiet: keep the
#                           key this account has when Dispatch still takes it, else use DISPATCH_KEY from the
#                           environment, checked first; with neither, stop and change nothing
#   DISPATCH_SETUP_SANDBOX  testing only: a folder standing in for the account. The user environment variables live
#                           in its user-env.json instead of the registry, the home folder (USERPROFILE) must be inside
#                           it, winget is never run, a file named no-python in it hides Python, and one named no-claude
#                           hides the claude command (as on a computer with only the Claude app).
#
# Filled in by Dispatch: its address, the same for everyone. The key is asked for when this runs (DSP-78).
$DispatchSite = {{SITE}}
$DispatchMcpUrl = {{MCP_URL}}
$DispatchKey = ''
$Computer = ''
$DispatchUser = ''
# The Dispatch skill (SKILL.md and the reference files it points to, DSP-97), dispatch-watch and the token hook, as
# base64: the same files clients/claude-code/bin/install-skill and install-hook install.
$SkillFiles = @('SKILL.md', 'lead.md', 'devs.md', 'one-agent.md', 'onboarding.md', 'connecting.md', 'tools.md', 'watch.md', 'points.md')
$Payload = @{
	'SKILL.md'            = {{FILE:SKILL.md}}
	'lead.md'             = {{FILE:lead.md}}
	'devs.md'             = {{FILE:devs.md}}
	'one-agent.md'        = {{FILE:one-agent.md}}
	'onboarding.md'       = {{FILE:onboarding.md}}
	'connecting.md'       = {{FILE:connecting.md}}
	'tools.md'            = {{FILE:tools.md}}
	'watch.md'            = {{FILE:watch.md}}
	'points.md'           = {{FILE:points.md}}
	'dispatch-watch'      = {{FILE:dispatch-watch}}
	'dispatch-tokens.py'  = {{FILE:dispatch-tokens.py}}
}

# What this does, step by step (DSP-57). Every message is for the person at the keyboard; the key is never shown.
#   check   reports what each step would do and changes nothing (it does call Dispatch to check the key).
#   repair  (or a double-click on a computer that's already set up, then Enter) does every step again.
#   remove  undoes every step: the Claude Code server, the token hook's entry, the skill, the key.
# Without the claude command (someone with only the Claude app's Code tab), the server goes straight into Claude
# Code's settings file (DSP-91).
$ErrorActionPreference = 'Stop'
$Mode = "$env:DISPATCH_SETUP_MODE".Trim().ToLowerInvariant()
$Check = ($Mode -eq 'check')
# rest: the token hook runs after Bash calls too, to measure check-ins made over REST (DSP-47); no-rest: not; '': as it is.
$Rest = "$env:DISPATCH_SETUP_REST".Trim().ToLowerInvariant()
$Gui = ("$env:DISPATCH_SETUP_GUI" -eq '1')
$Quiet = ("$env:DISPATCH_SETUP_QUIET" -eq '1')
# The key the caller's environment has (an agent's DISPATCH_KEY), for a quiet run on a computer without one saved.
$EnvKey = "$env:DISPATCH_KEY" -replace '\s', ''
$ResultFile = "$env:DISPATCH_SETUP_RESULT"
$LogFile = "$env:DISPATCH_SETUP_LOG"
$Sandbox = "$env:DISPATCH_SETUP_SANDBOX"
$ResultLines = @()
$Today = Get-Date -Format 'yyyy-MM-dd'
# The account's home folder: where Claude Code (and Python) look for it.
$UserHome = if ($env:USERPROFILE) { $env:USERPROFILE } else { $HOME }
$ClaudeDir = Join-Path $UserHome '.claude'
$ClaudeJson = Join-Path $UserHome '.claude.json'
$SettingsFile = Join-Path $ClaudeDir 'settings.json'
$SkillDir = Join-Path $ClaudeDir 'skills\dispatch'
$HookDir = Join-Path $ClaudeDir 'hooks'
$HookFile = Join-Path $HookDir 'dispatch-tokens.py'
$StateDir = Join-Path $UserHome '.config\dispatch'
$StateFile = Join-Path $StateDir 'windows-setup.json'
$RestRoot = "$DispatchSite/wp-json/"
if ($DispatchMcpUrl.LastIndexOf('mcp/dispatch') -gt 0) { $RestRoot = $DispatchMcpUrl.Substring(0, $DispatchMcpUrl.LastIndexOf('mcp/dispatch')) }
$HomePage = "$DispatchSite/wp-admin/admin.php?page=dispatch"

# Every message goes through Say: to the window (in colour), or for the installer to its progress page, and to the
# log if there is one.
function Say([string]$Text, [string]$Color) {
	if ($LogFile) { try { [IO.File]::AppendAllText($LogFile, "$Text`r`n", (New-Object Text.UTF8Encoding($false))) } catch { } }
	if ($Gui) { if ($Text.Trim()) { [Console]::Out.WriteLine($Text) }; return }
	if ($Color) { Write-Host $Text -ForegroundColor $Color } else { Write-Host $Text }
}
function Step([string]$Text) { Say ''; Say $Text 'Cyan' }
function Ok([string]$Text) { Say "  $Text" 'Green' }
function Note([string]$Text) { Say "  $Text" }
function Warn([string]$Text) { Say "  $Text" 'Yellow' }
function Would([string]$Text) { Say "  Would: $Text" 'Yellow' }

# The outcome, for the installer's pages: name=value lines, the message as one text= line per line.
function Add-Result([string]$Name, [string]$Value) { $script:ResultLines += ("$Name=" + ($Value -replace '[\r\n]', ' ')) }
function Write-Result([string]$Status, [string]$Text) {
	if (-not $ResultFile) { return }
	$lines = @("status=$Status") + $script:ResultLines
	foreach ($line in ($Text -split "`n")) { $lines += ('text=' + $line.TrimEnd()) }
	[IO.File]::WriteAllText($ResultFile, (($lines -join "`r`n") + "`r`n"), (New-Object Text.UnicodeEncoding($false, $false)))
}
function Stop-Setup([string]$Text, [int]$Code, [string]$Status = 'failed') {
	Say ''
	foreach ($line in ($Text -split "`n")) { Say $line 'Red' }
	Write-Result $Status $Text
	exit $Code
}

# The account's own environment variables (DISPATCH_KEY, DISPATCH_SITE). In a sandbox, a file stands in for them.
$SandboxEnv = if ($Sandbox) { Join-Path $Sandbox 'user-env.json' } else { '' }
function Read-SandboxEnv {
	$vars = @{}
	if (Test-Path -LiteralPath $SandboxEnv) {
		$json = Get-Content -LiteralPath $SandboxEnv -Raw -Encoding UTF8 | ConvertFrom-Json
		foreach ($p in $json.PSObject.Properties) { $vars[$p.Name] = "$($p.Value)" }
	}
	return $vars
}
function Get-UserVar([string]$Name) {
	if ($Sandbox) { return (Read-SandboxEnv)[$Name] }
	return [Environment]::GetEnvironmentVariable($Name, 'User')
}
function Set-UserVar([string]$Name, $Value) {
	if ($Sandbox) {
		$vars = Read-SandboxEnv
		if ($null -eq $Value) { $vars.Remove($Name) } else { $vars[$Name] = "$Value" }
		[IO.File]::WriteAllText($SandboxEnv, ($vars | ConvertTo-Json), (New-Object Text.UTF8Encoding($false)))
		return
	}
	[Environment]::SetEnvironmentVariable($Name, $Value, 'User')
}

# The key the installer's page took, read and its file deleted before anything else happens.
function Read-KeyFile {
	$f = "$env:DISPATCH_SETUP_KEYFILE"
	if (-not $f) { return '' }
	$k = ''
	try { $k = [IO.File]::ReadAllText($f) } catch { } finally { Remove-Item -LiteralPath $f -Force -ErrorAction SilentlyContinue }
	return ($k -replace '\s', '')
}
$PastedKey = ''
if ($Gui) { $PastedKey = Read-KeyFile }
Remove-Item Env:DISPATCH_SETUP_KEYFILE -ErrorAction SilentlyContinue

if ($Sandbox) {
	# Claude Code would follow CLAUDE_CONFIG_DIR out of the sandbox.
	Remove-Item Env:CLAUDE_CONFIG_DIR -ErrorAction SilentlyContinue
	$full = [IO.Path]::GetFullPath($Sandbox).TrimEnd('\') + '\'
	if (-not ([IO.Path]::GetFullPath($UserHome) + '\').StartsWith($full, [StringComparison]::OrdinalIgnoreCase)) {
		Stop-Setup "The sandbox's home folder (USERPROFILE, $UserHome) isn't inside the sandbox ($Sandbox). Nothing was changed." 1
	}
}

# Runs a program and returns its exit code and output. Its error output is just text here, never a stop.
function Run-Native([string]$Exe, [string[]]$Arguments) {
	$old = $ErrorActionPreference
	$ErrorActionPreference = 'Continue'
	try {
		$out = & $Exe @Arguments 2>&1 | ForEach-Object { "$_" }
		return @{ Code = $LASTEXITCODE; Out = (@($out) -join "`n") }
	} catch {
		return @{ Code = -1; Out = $_.Exception.Message }
	} finally {
		$ErrorActionPreference = $old
	}
}

function Is-Program([string]$Path) {
	return ($Path -and ($Path -match '\.(exe|cmd|bat)$') -and (Test-Path -LiteralPath $Path -PathType Leaf))
}

# Claude Code's command: on the PATH, or where its installers put it (the native installer, npm, winget, nvm).
function Find-Claude {
	if ($Sandbox -and (Test-Path -LiteralPath (Join-Path $Sandbox 'no-claude'))) { return $null }
	$candidates = @()
	Get-Command claude -CommandType Application -All -ErrorAction SilentlyContinue | ForEach-Object { $candidates += $_.Source }
	$candidates += "$UserHome\.local\bin\claude.exe"
	$candidates += "$env:APPDATA\npm\claude.cmd"
	$candidates += "$env:LOCALAPPDATA\Microsoft\WinGet\Links\claude.exe"
	$candidates += "$env:ProgramFiles\nodejs\claude.cmd"
	if ($env:NVM_SYMLINK) { $candidates += "$env:NVM_SYMLINK\claude.cmd" }
	foreach ($c in $candidates) {
		if (Is-Program $c) {
			$r = Run-Native $c @('--version')
			if ($r.Code -eq 0 -and $r.Out -match '\d+\.\d+') { return @{ Path = $c; Version = (($r.Out -split "`n")[0]).Trim() } }
		}
	}
	return $null
}

# Python 3, really: Windows has a python.exe that only offers to install Python from the Microsoft Store, so each
# candidate is run and has to say it is version 3. The answer is the real python.exe, which the token hook runs.
function Test-Python([string]$Exe, [string[]]$Before) {
	if (-not (Is-Program $Exe)) { return $null }
	$r = Run-Native $Exe ($Before + @('-c', 'import sys; print(sys.version_info[0]); print(sys.executable)'))
	$lines = @($r.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
	if ($r.Code -eq 0 -and $lines.Count -ge 2 -and $lines[0] -eq '3' -and (Test-Path -LiteralPath $lines[1] -PathType Leaf)) { return $lines[1] }
	return $null
}

function Find-Python {
	if ($Sandbox -and (Test-Path -LiteralPath (Join-Path $Sandbox 'no-python'))) { return $null }
	$onPath = @(Get-Command python, python3 -CommandType Application -All -ErrorAction SilentlyContinue | ForEach-Object { $_.Source })
	$store = @($onPath | Where-Object { $_ -like '*\Microsoft\WindowsApps\*' })
	foreach ($c in ($onPath | Where-Object { $_ -notlike '*\Microsoft\WindowsApps\*' })) { $p = Test-Python $c @(); if ($p) { return $p } }
	$launchers = @(Get-Command py -CommandType Application -All -ErrorAction SilentlyContinue | ForEach-Object { $_.Source })
	$launchers += "$env:LOCALAPPDATA\Programs\Python\Launcher\py.exe"
	$launchers += "$env:SystemRoot\py.exe"
	foreach ($c in $launchers) { $p = Test-Python $c @('-3'); if ($p) { return $p } }
	$installed = @()
	foreach ($dir in @("$env:LOCALAPPDATA\Programs\Python", "$env:ProgramFiles", "${env:ProgramFiles(x86)}")) {
		if ($dir -and (Test-Path -LiteralPath $dir)) {
			$installed += @(Get-ChildItem -LiteralPath $dir -Directory -Filter 'Python3*' -ErrorAction SilentlyContinue | Sort-Object Name -Descending | ForEach-Object { Join-Path $_.FullName 'python.exe' })
		}
	}
	foreach ($c in ($installed + $store)) { $p = Test-Python $c @(); if ($p) { return $p } }
	return $null
}

function Find-Winget {
	return (Get-Command winget -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1)
}

# Installs Python 3 for this account with winget, with no window, saying every so often that it's still going.
# Returns the python.exe it finds afterwards, or $null.
function Install-Python($Winget) {
	if ($Sandbox) { Note 'In the sandbox: winget is not run.'; return $null }
	Note 'Installing Python 3 with winget. This can take a few minutes...'
	$wingetArgs = @('install', '--id', 'Python.Python.3.13', '--exact', '--scope', 'user', '--silent', '--accept-package-agreements', '--accept-source-agreements', '--disable-interactivity')
	if (-not $Gui) {
		$old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
		& $Winget.Source @wingetArgs | Out-Host
		$ErrorActionPreference = $old
	} else {
		$out = [IO.Path]::GetTempFileName()
		$err = [IO.Path]::GetTempFileName()
		try {
			$p = Start-Process -FilePath $Winget.Source -ArgumentList $wingetArgs -NoNewWindow -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
			$started = Get-Date
			while (-not $p.WaitForExit(15000)) {
				$mins = [int][Math]::Floor(((Get-Date) - $started).TotalMinutes)
				Note "Still installing Python 3 ($mins min so far)..."
			}
		} catch {
			Warn "winget didn't start: $($_.Exception.Message)"
		} finally {
			Remove-Item -LiteralPath $out, $err -Force -ErrorAction SilentlyContinue
		}
	}
	return (Find-Python)
}

function Payload-Bytes([string]$Name) { return [Convert]::FromBase64String($Payload[$Name]) }

function Same-File([string]$Path, [string]$Name) {
	if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return $false }
	$have = [IO.File]::ReadAllBytes($Path)
	$want = Payload-Bytes $Name
	if ($have.Length -ne $want.Length) { return $false }
	for ($i = 0; $i -lt $have.Length; $i++) { if ($have[$i] -ne $want[$i]) { return $false } }
	return $true
}

function Write-Payload([string]$Path, [string]$Name) {
	New-Item -ItemType Directory -Force -Path (Split-Path -Parent $Path) | Out-Null
	[IO.File]::WriteAllBytes($Path, (Payload-Bytes $Name))
}

function Read-State {
	try { return (Get-Content -LiteralPath $StateFile -Raw -Encoding UTF8 | ConvertFrom-Json) } catch { return $null }
}

function Write-State($State) {
	New-Item -ItemType Directory -Force -Path $StateDir | Out-Null
	[IO.File]::WriteAllText($StateFile, ($State | ConvertTo-Json), (New-Object Text.UTF8Encoding($false)))
}

function Remove-IfEmpty([string]$Dir) {
	if ((Test-Path -LiteralPath $Dir -PathType Container) -and -not (Get-ChildItem -LiteralPath $Dir -Force)) {
		Remove-Item -LiteralPath $Dir -Force
	}
}

# Claude Code's two settings files, ~/.claude.json (the dispatch server) and ~/.claude/settings.json (the token hook),
# changed without the claude command or Python (DSP-91). Windows PowerShell 5.1's ConvertFrom-Json refuses a file with
# two keys that differ only in case, which Claude Code writes for project folders, so a file is never turned into
# objects and written back. It is read as text and checked to be JSON, and only the one entry Dispatch owns is put
# in, replaced or cut out: every other byte stays as it was. The new text is checked again, written to a temporary
# file beside the old one, then swapped in for it.
$JsonToken = '"(?:[^"\\\x00-\x1f]|\\["\\/bfnrt]|\\u[0-9a-fA-F]{4})*"|[{}\[\]:,]|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null|\S'

# The text as tokens, with where each value ends (End[i]: the last token of the value starting at token i). $null when
# the text isn't one JSON object.
function Read-Json([string]$Text) {
	$ms = [regex]::Matches($Text, $JsonToken)
	$n = $ms.Count
	$tok = New-Object 'string[]' $n
	$at = New-Object 'int[]' $n
	$end = New-Object 'int[]' $n
	$stack = New-Object 'System.Collections.Generic.Stack[int]'
	$expect = 'value'
	for ($i = 0; $i -lt $n; $i++) {
		$s = $ms[$i].Value; $tok[$i] = $s; $at[$i] = $ms[$i].Index
		$c = $s[0]
		if ($expect -eq 'after') {
			if ($stack.Count -eq 0) { return $null }
			$open = $tok[$stack.Peek()]
			if ($s -eq ',') { $expect = $(if ($open -eq '{') { 'key' } else { 'value' }); continue }
			if (($s -eq '}' -and $open -eq '{') -or ($s -eq ']' -and $open -eq '[')) { $end[$stack.Pop()] = $i; continue }
			return $null
		}
		if ($expect -eq 'colon') { if ($s -ne ':') { return $null }; $expect = 'value'; continue }
		if ($expect -eq 'key' -or $expect -eq 'firstkey') {
			if ($c -eq '"' -and $s.Length -ge 2) { $expect = 'colon'; continue }
			if ($expect -eq 'firstkey' -and $s -eq '}') { $end[$stack.Pop()] = $i; $expect = 'after'; continue }
			return $null
		}
		if ($s -eq '{') { $stack.Push($i); $expect = 'firstkey'; continue }
		if ($s -eq '[') { $stack.Push($i); $expect = 'firstvalue'; continue }
		if ($expect -eq 'firstvalue' -and $s -eq ']') { $end[$stack.Pop()] = $i; $expect = 'after'; continue }
		# A string, or true, false, null or a number (a lone character that is none of these is an error).
		if (($c -eq '"' -and $s.Length -ge 2) -or ($s.Length -gt 1 -and '-0123456789tfn'.IndexOf($c) -ge 0) -or ('0123456789'.IndexOf($c) -ge 0)) {
			$end[$i] = $i; $expect = 'after'; continue
		}
		return $null
	}
	if ($n -eq 0 -or $stack.Count -ne 0 -or $expect -ne 'after' -or $tok[0] -ne '{') { return $null }
	return @{ Text = $Text; Tok = $tok; At = $at; End = $end }
}

# The entries of the object or array whose first token is $O: @{ KeyTok (objects only); Val; Last } each.
function Get-JsonEntries($J, [int]$O) {
	$list = New-Object 'System.Collections.Generic.List[object]'
	$isObject = ($J.Tok[$O] -eq '{')
	$i = $O + 1
	while ($i -lt $J.End[$O]) {
		$v = if ($isObject) { $i + 2 } else { $i }
		$list.Add(@{ KeyTok = $(if ($isObject) { $i } else { -1 }); Val = $v; Last = $J.End[$v] })
		$i = $J.End[$v] + 1
		if ($J.Tok[$i] -eq ',') { $i++ }
	}
	return ,$list
}

function Get-JsonSpan($J, $Entry) {
	$from = $J.At[$Entry.Val]
	return $J.Text.Substring($from, $J.At[$Entry.Last] + $J.Tok[$Entry.Last].Length - $from)
}

# The member $Name of the object at token $O, or $null. Two with that exact name: refused, as it's unclear which counts.
function Find-JsonMember($J, [int]$O, [string]$Name) {
	$found = @(foreach ($e in (Get-JsonEntries $J $O)) { if ($J.Tok[$e.KeyTok] -ceq ('"' + $Name + '"')) { $e } })
	if ($found.Count -gt 1) { throw "Claude Code's settings have `"$Name`" twice, so setup left them alone." }
	if ($found.Count -eq 1) { return $found[0] }
	return $null
}

function Quote-Json([string]$S) {
	$sb = New-Object Text.StringBuilder
	[void]$sb.Append('"')
	foreach ($ch in $S.ToCharArray()) {
		if ($ch -eq [char]'"') { [void]$sb.Append('\"') }
		elseif ($ch -eq [char]'\') { [void]$sb.Append('\\') }
		elseif ([int]$ch -lt 32) { [void]$sb.Append(('\u{0:x4}' -f [int]$ch)) }
		else { [void]$sb.Append($ch) }
	}
	[void]$sb.Append('"')
	return $sb.ToString()
}

function Unquote-Json([string]$T) {
	$inner = $T.Substring(1, $T.Length - 2)
	return [regex]::Replace($inner, '\\(u[0-9a-fA-F]{4}|.)', {
		param($m)
		$e = $m.Groups[1].Value
		switch -CaseSensitive ($e.Substring(0, 1)) {
			'u' { return [string][char][Convert]::ToInt32($e.Substring(1), 16) }
			'n' { return "`n" }
			'r' { return "`r" }
			't' { return "`t" }
			'b' { return [string][char]8 }
			'f' { return [string][char]12 }
			default { return $e }
		}
	})
}

# A value (strings, whole numbers, [ordered] objects and arrays) as JSON, laid out like the file around it: on lines
# indented from $Indent, or on one line when the file is.
function Render-Json($Value, [string]$Indent, $F) {
	if ($Value -is [string]) { return (Quote-Json $Value) }
	if ($Value -is [int]) { return [string]$Value }
	$inner = $Indent + $F.Unit
	$colon = $(if ($F.Pretty) { ': ' } else { ':' })
	if ($Value -is [System.Collections.IDictionary]) {
		$parts = @(foreach ($k in $Value.Keys) { (Quote-Json $k) + $colon + (Render-Json $Value[$k] $inner $F) })
		$open = '{'; $close = '}'
	} else {
		$parts = @(foreach ($x in $Value) { Render-Json $x $inner $F })
		$open = '['; $close = ']'
	}
	if ($parts.Count -eq 0) { return $open + $close }
	if (-not $F.Pretty) { return $open + ($parts -join ',') + $close }
	return $open + $F.Nl + $inner + ($parts -join (',' + $F.Nl + $inner)) + $F.Nl + $Indent + $close
}

# The spaces or tabs a line starts with: the line holding character $Pos.
function Get-LineIndent([string]$Text, [int]$Pos) {
	$start = $Text.LastIndexOf([char]10, [Math]::Max($Pos - 1, 0)) + 1
	if ($Pos -eq 0) { $start = 0 }
	$k = $start
	while ($k -lt $Text.Length -and ($Text[$k] -eq [char]' ' -or $Text[$k] -eq [char]"`t")) { $k++ }
	return $Text.Substring($start, $k - $start)
}

# How the file is laid out: its line ending, its indent step, and whether it's on lines at all.
function Get-JsonFormat($J, [bool]$New) {
	$nl = $(if ($J.Text.Contains("`r`n")) { "`r`n" } else { "`n" })
	$unit = '  '
	if ($J.End[0] -gt 1) { $u = Get-LineIndent $J.Text $J.At[1]; if ($u -and $J.Text.Substring($J.At[0], $J.At[1] - $J.At[0]).Contains("`n")) { $unit = $u } }
	return @{ Nl = $nl; Unit = $unit; Pretty = ($New -or $J.Text.Contains("`n")) }
}

# The text with $Value added as the last entry of the object or array at token $O ($Prefix: '"name": ' for an object).
function Add-JsonEntry($J, [int]$O, [string]$Prefix, $Value, $F) {
	$text = $J.Text
	$close = $J.End[$O]
	if ($close -eq $O + 1) {
		$from = $J.At[$O] + 1
		$to = $J.At[$close]
		if ($F.Pretty) {
			$outer = Get-LineIndent $text $J.At[$O]
			$inner = $outer + $F.Unit
			$add = $F.Nl + $inner + $Prefix + (Render-Json $Value $inner $F) + $F.Nl + $outer
		} else {
			$add = $Prefix + (Render-Json $Value '' $F)
		}
		return $text.Substring(0, $from) + $add + $text.Substring($to)
	}
	# Laid out like the first entry: the same space before it, the same indent.
	$gap = $text.Substring($J.At[$O] + 1, $J.At[$O + 1] - $J.At[$O] - 1)
	$here = @{ Nl = $F.Nl; Unit = $F.Unit; Pretty = $gap.Contains("`n") }
	$indent = $(if ($here.Pretty) { Get-LineIndent $text $J.At[$O + 1] } else { '' })
	if ($here.Pretty -eq $false) { $Prefix = $Prefix -replace ': $', ':' }
	$pos = $J.At[$close - 1] + $J.Tok[$close - 1].Length
	return $text.Substring(0, $pos) + ',' + $gap + $Prefix + (Render-Json $Value $indent $here) + $text.Substring($pos)
}

# The text with member $Name of the object at $O set to $Value, in place when it's there, else added at the end.
function Set-JsonMember($J, [int]$O, [string]$Name, $Value, $F) {
	$m = Find-JsonMember $J $O $Name
	if (-not $m) { return (Add-JsonEntry $J $O ((Quote-Json $Name) + $(if ($F.Pretty) { ': ' } else { ':' })) $Value $F) }
	$from = $J.At[$m.Val]
	$to = $J.At[$m.Last] + $J.Tok[$m.Last].Length
	return $J.Text.Substring(0, $from) + (Render-Json $Value (Get-LineIndent $J.Text $J.At[$m.KeyTok]) $F) + $J.Text.Substring($to)
}

# The text with entry $K of $Entries (the object's or array's at $O) cut out, with its comma.
function Remove-JsonEntry($J, [int]$O, $Entries, [int]$K) {
	$text = $J.Text
	$start = { param($e) if ($e.KeyTok -ge 0) { $J.At[$e.KeyTok] } else { $J.At[$e.Val] } }
	$stop = { param($e) $J.At[$e.Last] + $J.Tok[$e.Last].Length }
	if ($Entries.Count -eq 1) { $from = $J.At[$O] + 1; $to = $J.At[$J.End[$O]] }
	elseif ($K -lt $Entries.Count - 1) { $from = & $start $Entries[$K]; $to = & $start $Entries[$K + 1] }
	else { $from = & $stop $Entries[$K - 1]; $to = & $stop $Entries[$K] }
	return $text.Substring(0, $from) + $text.Substring($to)
}

# A settings file as text: @{ Text; Bom; Missing }. Refused when it isn't UTF-8.
function Read-SettingsFile([string]$Path) {
	if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return @{ Text = ''; Bom = $false; Missing = $true } }
	$bytes = [IO.File]::ReadAllBytes($Path)
	$bom = ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF)
	$skip = $(if ($bom) { 3 } else { 0 })
	try { $text = (New-Object Text.UTF8Encoding($false, $true)).GetString($bytes, $skip, $bytes.Length - $skip) }
	catch { throw "$Path isn't plain text, so setup left it alone." }
	return @{ Text = $text; Bom = $bom; Missing = (-not $text.Trim()) }
}

# Saves the new text: checked to be JSON, written beside the file, then swapped in for it.
function Write-SettingsFile([string]$Path, [string]$Text, [bool]$Bom) {
	if (-not (Read-Json $Text)) { throw "Setup's change to $Path wasn't valid JSON, so it wasn't saved. Nothing was changed there." }
	New-Item -ItemType Directory -Force -Path (Split-Path -Parent $Path) | Out-Null
	$tmp = "$Path.dispatch-setup-" + [guid]::NewGuid().ToString('N') + '.tmp'
	try {
		$body = (New-Object Text.UTF8Encoding($false)).GetBytes($Text)
		$out = [IO.File]::Open($tmp, 'CreateNew', 'Write', 'None')
		try {
			if ($Bom) { $out.Write([byte[]](0xEF, 0xBB, 0xBF), 0, 3) }
			$out.Write($body, 0, $body.Length)
			$out.Flush($true)
		} finally { $out.Dispose() }
		if (Test-Path -LiteralPath $Path) {
			# Replace keeps the file's permissions; a program holding it open can refuse that, so then copy over it.
			try { [IO.File]::Replace($tmp, $Path, [NullString]::Value) } catch { [IO.File]::Copy($tmp, $Path, $true) }
		} else {
			[IO.File]::Move($tmp, $Path)
		}
	} finally {
		Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue
	}
}

function Read-SettingsJson([string]$Path) {
	$f = Read-SettingsFile $Path
	$text = $(if ($f.Missing) { '{}' } else { $f.Text })
	$J = Read-Json $text
	if (-not $J) { throw "Claude Code's settings file $Path isn't valid JSON, so setup left it alone. Open Claude Code once (it repairs it), then run this setup again." }
	return @{ J = $J; Bom = $f.Bom; Missing = $f.Missing; F = (Get-JsonFormat $J $f.Missing) }
}

# The entry `claude mcp add --scope user` writes. The key and the name stay as references, read when Claude Code starts.
function Get-DispatchServer {
	return [ordered]@{ type = 'http'; url = $DispatchMcpUrl; headers = [ordered]@{ 'Authorization' = 'Basic ${DISPATCH_KEY}'; 'X-Dispatch-Agent' = '${DISPATCH_AGENT:-}' } }
}

# The address of the dispatch server Claude Code has for this user, read without changing anything: '' when there's
# none, $null when it can't tell.
function Read-McpUrl {
	try {
		$s = Read-SettingsJson $ClaudeJson
		$J = $s.J
		$servers = Find-JsonMember $J 0 'mcpServers'
		if (-not $servers -or $J.Tok[$servers.Val] -ne '{') { return '' }
		$d = Find-JsonMember $J $servers.Val 'dsp'
		if (-not $d) { $d = Find-JsonMember $J $servers.Val 'dispatch' }
		if (-not $d) { return '' }
		if ($J.Tok[$d.Val] -ne '{') { return $null }
		$u = Find-JsonMember $J $d.Val 'url'
		if (-not $u -or $J.Tok[$u.Val][0] -ne [char]'"') { return $null }
		return (Unquote-Json $J.Tok[$u.Val])
	} catch {
		return $null
	}
}

# Takes the server named $Name out of ~/.claude.json, leaving everything else as it was. True when it was there.
function Remove-McpServer([string]$Name) {
	$s = Read-SettingsJson $ClaudeJson
	$J = $s.J
	$servers = Find-JsonMember $J 0 'mcpServers'
	if (-not $servers) { return $false }
	if ($J.Tok[$servers.Val] -ne '{') { throw "Claude Code's settings ($ClaudeJson) have an mcpServers entry setup doesn't understand, so it left them alone." }
	$entries = Get-JsonEntries $J $servers.Val
	$k = -1
	for ($i = 0; $i -lt $entries.Count; $i++) { if ($J.Tok[$entries[$i].KeyTok] -ceq ('"' + $Name + '"')) { $k = $i } }
	if ($k -lt 0) { return $false }
	$new = Remove-JsonEntry $J $servers.Val $entries $k
	if ($s.Missing) { $new += $s.F.Nl }
	Write-SettingsFile $ClaudeJson $new $s.Bom
	return $true
}

# Puts the dispatch server into ~/.claude.json, or takes it out ($Remove), without the claude command. It is named
# dsp: the Claude app won't load a server named dispatch, since it reserves the name (DSP-145), so one from before goes.
# Returns 'added', 'replaced', 'same', 'removed' or 'none'.
function Set-DispatchServer([bool]$Remove) {
	$old = Remove-McpServer 'dispatch'
	if ($Remove) {
		$now = Remove-McpServer 'dsp'
		return $(if ($old -or $now) { 'removed' } else { 'none' })
	}
	$s = Read-SettingsJson $ClaudeJson
	$J = $s.J
	$servers = Find-JsonMember $J 0 'mcpServers'
	if ($servers -and $J.Tok[$servers.Val] -ne '{') { throw "Claude Code's settings ($ClaudeJson) have an mcpServers entry setup doesn't understand, so it left them alone." }
	$want = Get-DispatchServer
	if (-not $servers) {
		$new = Set-JsonMember $J 0 'mcpServers' ([ordered]@{ dsp = $want }) $s.F
		$result = $(if ($old) { 'replaced' } else { 'added' })
	} else {
		$d = Find-JsonMember $J $servers.Val 'dsp'
		if ($d -and ((Get-JsonSpan $J $d) -ceq (Render-Json $want (Get-LineIndent $J.Text $J.At[$d.KeyTok]) $s.F))) { return $(if ($old) { 'replaced' } else { 'same' }) }
		$new = Set-JsonMember $J $servers.Val 'dsp' $want $s.F
		$result = $(if ($d -or $old) { 'replaced' } else { 'added' })
	}
	if ($s.Missing) { $new += $s.F.Nl }
	Write-SettingsFile $ClaudeJson $new $s.Bom
	return $result
}

# The token hook's entries in ~/.claude/settings.json, the same ones clients/claude-code/hooks/install-settings.py writes: after the
# check-out and check-in tools, before compaction (PreCompact, DSP-104), at session start (SessionStart, DSP-105) and at
# session end (SessionEnd, DSP-107), and before each Dispatch call (PreToolUse: the session's agent name, DSP-101).
function Get-HookGroups([string]$Python, [bool]$Bash) {
	$command = '"' + $Python.Replace('\', '/') + '" "' + $HookFile.Replace('\', '/') + '"'
	$run = @([ordered]@{ type = 'command'; command = $command; timeout = 30 })
	return [ordered]@{
		# Both server names while machines move over to dsp (DSP-145); Write and Edit, so an agent's change to a Dispatch
		# project's CLAUDE.md asks the person first (DSP-171).
		PreToolUse   = [ordered]@{ matcher = 'mcp__(dsp|dispatch)__.*|Write|Edit'; hooks = $run }
		PostToolUse  = [ordered]@{ matcher = 'mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit' + $(if ($Bash) { '|Bash' } else { '' }); hooks = $run }
		PreCompact   = [ordered]@{ hooks = $run }
		SessionStart = [ordered]@{ matcher = 'startup|resume|clear|compact'; hooks = $run }
		SessionEnd   = [ordered]@{ hooks = $run }
	}
}

# Puts the token hook into ~/.claude/settings.json (run by $Python), or takes it out ($Remove): for each event, every
# entry that runs dispatch-tokens.py goes, and one new one is added. A dated copy of the file is kept first. Returns
# 'added', 'same', 'removed' or 'none'.
function Set-TokenHook([string]$Python, [bool]$Remove) {
	$s = Read-SettingsJson $SettingsFile
	$J = $s.J
	$F = $s.F
	# Bash too only when asked (rest), since it starts the hook on every Bash call; with neither, as installed (DSP-47).
	$bash = $(if ($Rest -eq 'rest') { $true } elseif ($Rest -eq 'no-rest') { $false } else { $J.Text.Contains('"mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash"') -or $J.Text.Contains('"mcp__dispatch__check_(out|out_next|in)|Write|Edit|Bash"') })
	$groups = $(if ($Remove) { $null } else { Get-HookGroups $Python $bash })
	$any = $false
	foreach ($event in @('PreToolUse', 'PostToolUse', 'PreCompact', 'SessionStart', 'SessionEnd')) {
		$group = $(if ($Remove) { $null } else { $groups[$event] })
		$changed = $false
		$same = $false
		while ($true) {
			$hooks = Find-JsonMember $J 0 'hooks'
			if (-not $hooks) { $list = $null; break }
			if ($J.Tok[$hooks.Val] -ne '{') { throw "Claude Code's settings ($SettingsFile) have a hooks entry setup doesn't understand, so it left them alone." }
			$list = Find-JsonMember $J $hooks.Val $event
			if (-not $list) { break }
			if ($J.Tok[$list.Val] -ne '[') { throw "Claude Code's settings ($SettingsFile) have a $event entry setup doesn't understand, so it left them alone." }
			$items = Get-JsonEntries $J $list.Val
			$ours = @(for ($i = 0; $i -lt $items.Count; $i++) { if ((Get-JsonSpan $J $items[$i]).Contains('dispatch-tokens.py')) { $i } })
			if ($ours.Count -eq 0) { break }
			if (-not $Remove -and -not $changed -and $ours.Count -eq 1) {
				$item = $items[$ours[0]]
				# Laid out either way: in a list written on one line (theirs) it went in on one line too.
				if (((Get-JsonSpan $J $item) -replace '\s', '') -ceq ((Render-Json $group (Get-LineIndent $J.Text $J.At[$item.Val]) $F) -replace '\s', '')) { $same = $true; break }
			}
			$J = Read-Json (Remove-JsonEntry $J $list.Val $items $ours[0])
			$changed = $true
		}
		if ($changed) { $any = $true }
		if ($Remove -and $changed -and (Get-JsonEntries $J $list.Val).Count -eq 0) {
			# A list only Dispatch's entry was in goes too, so taking it out leaves the file as it was.
			$hooks = Find-JsonMember $J 0 'hooks'
			$members = Get-JsonEntries $J $hooks.Val
			$k = @(for ($i = 0; $i -lt $members.Count; $i++) { if ($J.Tok[$members[$i].KeyTok] -ceq ('"' + $event + '"')) { $i } })[0]
			$J = Read-Json (Remove-JsonEntry $J $hooks.Val $members $k)
		}
		if ($Remove -or $same) { continue }
		if (-not $hooks) { $new = Set-JsonMember $J 0 'hooks' ([ordered]@{ $event = @($group) }) $F }
		elseif (-not $list) { $new = Set-JsonMember $J $hooks.Val $event @($group) $F }
		else { $new = Add-JsonEntry $J $list.Val '' $group $F }
		$J = Read-Json $new
		$any = $true
	}
	if (-not $any) { return $(if ($Remove) { 'none' } else { 'same' }) }
	$new = $J.Text
	if ($s.Missing) { $new += $F.Nl }
	$kept = Join-Path $ClaudeDir "settings.json.before-dispatch-hook-$Today"
	if (-not $s.Missing -and -not (Test-Path -LiteralPath $kept)) { Copy-Item -LiteralPath $SettingsFile -Destination $kept }
	Write-SettingsFile $SettingsFile $new $s.Bom
	return $(if ($Remove) { 'removed' } else { 'added' })
}

# Calls whoami with a key, over the network. Returns @{ Ok; Text; Who }, and Final when another try can't help.
function Check-Key([string]$Key) {
	[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
	try {
		$who = Invoke-RestMethod -Method Get -Uri ($RestRoot + 'wp-abilities/v1/abilities/dispatch/whoami/run') -Headers @{ Authorization = "Basic $Key" } -TimeoutSec 30 -UseBasicParsing
	} catch {
		$status = 0
		if ($_.Exception.Response) { $status = [int]$_.Exception.Response.StatusCode }
		if ($status -eq 401 -or $status -eq 403) {
			return @{ Ok = $false; Text = "Dispatch didn't accept that key. Check you copied all of it (the Copy button on your Dispatch home copies it whole),`nor make a new one there: $HomePage" }
		}
		if ($status -gt 0) {
			return @{ Ok = $false; Text = "Dispatch answered with an error ($status). Wait a few minutes and try again.`nIf it keeps happening, tell the person who runs your Dispatch." }
		}
		return @{ Ok = $false; Text = "Couldn't reach Dispatch at $DispatchSite ($($_.Exception.Message)).`nCheck this computer's internet connection, then try again." }
	}
	if (-not $who.can_write) {
		return @{ Ok = $false; Final = $true; Text = "Your Dispatch login ($($who.user)) can't change anything in Dispatch.`nAsk the person who runs your Dispatch to make it a Dispatch user, then run this again." }
	}
	return @{ Ok = $true; Who = $who; Text = "Dispatch knows this computer as `"$($who.agent)`" (your login: $($who.user))." }
}

# A pasted key: the right shape, then checked with Dispatch.
function Test-PastedKey([string]$Typed) {
	if ($Typed -notmatch '^[A-Za-z0-9+/]+=*$') {
		return @{ Ok = $false; Text = "That doesn't look like a Dispatch key: a key is one long line of letters and digits. Copy it again and paste it." }
	}
	return (Check-Key $Typed)
}

# Asks for the key, made and copied on the Dispatch home page, until Dispatch takes one. What's typed shows as stars
# and is never written out. Returns @{ Key; Who }, or $null when the person presses Enter on its own to stop.
function Ask-Key {
	while ($true) {
		Write-Host ''
		Note "Paste your Dispatch key and press Enter. No key yet? Make one on your Dispatch home: $HomePage"
		Note '(Ctrl+V or a right-click pastes it. It shows as stars. Press Enter on its own to stop.)'
		$secure = Read-Host '  Your key' -AsSecureString
		$bstr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
		try { $typed = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
		$typed = $typed -replace '\s', ''
		if (-not $typed) { return $null }
		$k = Test-PastedKey $typed
		if ($k.Ok) { return @{ Key = $typed; Who = $k.Who; Text = $k.Text } }
		foreach ($line in ($k.Text -split "`n")) { Warn $line }
		if ($k.Final) { Stop-Setup 'Nothing more was changed.' 1 }
	}
}

# Asks Claude Code whether it can reach the dispatch server. Returns 'connected', 'failed', 'missing' or 'unknown'.
# Not for check: Claude Code updates its own settings file when asked.
function Claude-Sees([string]$Claude) {
	$r = Run-Native $Claude @('mcp', 'get', 'dsp')
	if ($r.Out -match 'No MCP server') { return 'missing' }
	if ($r.Out -match 'Status:[^\n]*\bConnected\b') { return 'connected' }
	if ($r.Out -match 'Status:[^\n]*Failed') { return 'failed' }
	return 'unknown'
}

# For the installer's key page: is there a key Dispatch takes (the one pasted, or else the one this account has),
# and are Claude Code, Python and winget here? Changes nothing.
function Do-Look {
	$claude = Find-Claude
	Add-Result 'claude' $(if ($claude) { $claude.Path } else { '' })
	$python = Find-Python
	Add-Result 'python' "$python"
	Add-Result 'winget' $(if (Find-Winget) { 'yes' } else { 'no' })
	if ($PastedKey) {
		$k = Test-PastedKey $PastedKey
	} else {
		$saved = Get-UserVar 'DISPATCH_KEY'
		if ($saved) {
			$k = Check-Key $saved
			if (-not $k.Ok) { $k.Text = "The Dispatch key this Windows account has doesn't work any more. Paste a new one.`n$($k.Text)" }
		} else {
			$k = @{ Ok = $false; Text = "Paste your Dispatch key first. No key yet? Make one on your Dispatch home: $HomePage" }
		}
	}
	if ($k.Ok) {
		Add-Result 'key' 'ok'
		Write-Result 'looked' $k.Text
		exit 0
	}
	Add-Result 'key' 'bad'
	Write-Result 'badkey' $k.Text
	exit 1
}

function Do-Remove {
	Step 'Taking Dispatch off this Windows account'
	$claude = Find-Claude
	if ($claude) {
		$old = Run-Native $claude.Path @('mcp', 'remove', 'dispatch', '--scope', 'user')
		$r = Run-Native $claude.Path @('mcp', 'remove', 'dsp', '--scope', 'user')
		if ($r.Code -eq 0 -or $old.Code -eq 0) { Ok 'Removed the dispatch server (dsp) from Claude Code.' } else { Note 'Claude Code had no dispatch server for this account.' }
	} else {
		# No claude command: straight out of Claude Code's settings file, a copy of it kept first.
		$backup = "$ClaudeJson.before-dispatch-setup-$Today"
		if ((Read-McpUrl) -ne '' -and (Test-Path -LiteralPath $ClaudeJson) -and -not (Test-Path -LiteralPath $backup)) { Copy-Item -LiteralPath $ClaudeJson -Destination $backup }
		if ((Set-DispatchServer $true) -eq 'removed') { Ok "Took the dispatch server out of Claude Code's settings ($ClaudeJson)." }
		else { Note 'Claude Code had no dispatch server for this account.' }
	}

	$state = Read-State
	# Setup made Claude Code's settings file (no Claude app had run yet): if nothing else is in it now, it goes too,
	# with the copies setup kept of its own writing.
	if ($state -and $state.claude_json_made -and (Test-Path -LiteralPath $ClaudeJson) -and (([IO.File]::ReadAllText($ClaudeJson)) -replace '\s', '') -eq '{"mcpServers":{}}') {
		Remove-Item -LiteralPath $ClaudeJson -Force
		Get-ChildItem -LiteralPath $UserHome -Filter '.claude.json.before-dispatch-setup-*' -Force -ErrorAction SilentlyContinue | Remove-Item -Force
		Ok "Deleted the Claude Code settings file setup had made, now empty."
	}
	if ((Set-TokenHook '' $true) -eq 'removed') {
		Ok "Took the token hook out of Claude Code's settings ($SettingsFile)."
		# Setup made the settings file: if nothing else is in it now, it goes too.
		if ($state -and $state.settings_made -and (([IO.File]::ReadAllText($SettingsFile)) -replace '\s', '') -eq '{"hooks":{}}') {
			Remove-Item -LiteralPath $SettingsFile -Force
			Ok 'Deleted the settings file setup had made, now empty.'
		}
	} else {
		Note "Claude Code's settings have no token hook."
	}
	if (Test-Path -LiteralPath $HookFile) { Remove-Item -LiteralPath $HookFile -Force; Ok 'Deleted the token hook.' }
	Remove-IfEmpty $HookDir

	$had = $false
	foreach ($name in ($SkillFiles + 'dispatch-watch')) {
		$f = Join-Path $SkillDir $name
		if (Test-Path -LiteralPath $f) { Remove-Item -LiteralPath $f -Force; $had = $true }
	}
	Remove-IfEmpty $SkillDir
	Remove-IfEmpty (Join-Path $ClaudeDir 'skills')
	if ($had) { Ok 'Deleted the Dispatch skill.' } else { Note 'The Dispatch skill was not installed.' }

	$hadKey = [bool](Get-UserVar 'DISPATCH_KEY')
	Set-UserVar 'DISPATCH_KEY' $null
	Set-UserVar 'DISPATCH_SITE' $null
	if ($hadKey) { Ok 'Deleted the Dispatch key from this Windows account (DISPATCH_KEY).' } else { Note 'No Dispatch key was saved on this Windows account.' }

	foreach ($name in @('windows-setup.json', 'token-marks.json', 'token-hook.log', 'token-hook.log.old')) {
		Remove-Item -LiteralPath (Join-Path $StateDir $name) -Force -ErrorAction SilentlyContinue
	}
	Get-ChildItem -LiteralPath $StateDir -Filter '.marks-*' -Force -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
	Remove-IfEmpty $StateDir
	Remove-IfEmpty (Join-Path $UserHome '.config')

	# With no settings file before setup, its dated copies are only of what setup itself wrote.
	if ($state -and $state.settings_made) {
		Get-ChildItem -LiteralPath $ClaudeDir -Filter 'settings.json.before-dispatch-hook-*' -Force -ErrorAction SilentlyContinue | Remove-Item -Force
	}
	$backups = @(Get-ChildItem -LiteralPath $UserHome -Filter '.claude.json.before-dispatch-setup-*' -Force -ErrorAction SilentlyContinue) + @(Get-ChildItem -LiteralPath $ClaudeDir -Filter 'settings.json.before-dispatch-hook-*' -Force -ErrorAction SilentlyContinue)
	if ($backups.Count -gt 0) {
		Note 'The copies setup kept of your Claude Code settings are still there, in case you want one back:'
		foreach ($b in $backups) { Note "  $($b.FullName)" }
	}
	$keyName = if ($state -and $state.computer) { "`"$($state.computer)`"" } else { "this computer's key" }
	$done = "Dispatch is off this Windows account.`nThe key itself still works until it's revoked: on your Dispatch home ($HomePage)`nrevoke $keyName. Close any open Claude Code windows (and quit the Claude app) so they forget it too."
	Say ''
	foreach ($line in ($done -split "`n")) { Say $line 'Green' }
	Write-Result 'removed' $done
	exit 0
}

try {
	Say ''
	Say 'Dispatch setup for this Windows account'
	if ($Check) { Say 'Checking only: nothing on this computer will change.' 'Yellow' }
	if ($Sandbox) { Say "Sandbox: every change goes to $Sandbox" 'Yellow' }
	if ($Mode -and @('check', 'repair', 'install', 'remove', 'look') -notcontains $Mode) {
		Stop-Setup "`"$Mode`" isn't something this file does. Run it with check, repair or remove, or with nothing." 1
	}
	if ($Rest -and @('rest', 'no-rest') -notcontains $Rest) {
		Stop-Setup "`"$Rest`" isn't something this file does. After repair, say rest (measure check-ins made over REST) or no-rest." 1
	}
	if ($Mode -eq 'look') { Do-Look }

	$state = Read-State
	# Whether Claude Code had a settings file before setup first ran: if not, remove deletes the one setup made.
	$settingsMade = if ($state) { [bool]$state.settings_made } else { -not (Test-Path -LiteralPath $SettingsFile) }
	$claudeJsonMade = if ($state) { [bool]$state.claude_json_made } else { -not (Test-Path -LiteralPath $ClaudeJson) }
	$already = ($state -or (Get-UserVar 'DISPATCH_KEY') -or (Test-Path -LiteralPath (Join-Path $SkillDir 'SKILL.md')))
	if ($Mode -eq 'remove') { Do-Remove }
	if (-not $Mode -and $already -and -not $Gui -and -not $Quiet) {
		Write-Host ''
		Write-Host 'Dispatch is already set up for this Windows account.'
		Write-Host '  To repair it (set everything up again), press Enter.'
		Write-Host '  To take Dispatch off this account, type remove and press Enter.'
		Write-Host '  To leave it as it is, close this window.'
		$answer = (Read-Host 'Your choice').Trim().ToLowerInvariant()
		if ($answer -eq 'remove') { Do-Remove }
	}
	if ($Gui -and $already) { Note 'Dispatch is already set up for this Windows account: repairing it.' }

	# 1. Claude Code
	Step 'Step 1 of 6: Claude Code'
	$claude = Find-Claude
	if ($claude) {
		Ok "Found Claude Code $($claude.Version) ($($claude.Path))."
	} else {
		Note "The claude command isn't installed for this Windows account. That's fine for the Claude app's Code tab:"
		Note "setup adds Dispatch to Claude Code's settings itself ($ClaudeJson)."
	}

	# 2. Python 3, for the token hook
	Step 'Step 2 of 6: Python 3 (Dispatch uses it to count the tokens each story takes)'
	$python = Find-Python
	if ($python) {
		Ok "Found Python 3 ($python)."
	} elseif ($Check) {
		Would "offer to install Python 3 with winget, since it isn't installed."
	} else {
		Warn "Python 3 isn't installed."
		$winget = Find-Winget
		if (-not $winget) {
			Warn 'It can be installed from https://www.python.org/downloads/ ; then run this setup again.'
		} elseif ($Gui -or $Quiet) {
			if ("$env:DISPATCH_SETUP_PYTHON" -eq 'yes') { $python = Install-Python $winget }
			else { Note 'You chose not to install it now.' }
		} else {
			$answer = (Read-Host '  Install Python 3 now? Type y and press Enter (or just Enter to skip)').Trim().ToLowerInvariant()
			if ($answer -eq 'y' -or $answer -eq 'yes') { $python = Install-Python $winget }
		}
		if ($python) { Ok "Installed Python 3 ($python)." }
		elseif ($winget -and ("$env:DISPATCH_SETUP_PYTHON" -eq 'yes')) { Warn "Python 3 didn't install. You can install it from https://www.python.org/downloads/ and run this setup again." }
		if (-not $python) { Warn 'Carrying on without the token hook: Dispatch works, but stories will show tokens as not measured.' }
	}

	# 3. The key: the one this account already has, if Dispatch still takes it and the person keeps it, or one pasted
	# in from the Dispatch home page and checked with Dispatch before anything is saved.
	Step 'Step 3 of 6: your Dispatch key'
	$oldKey = Get-UserVar 'DISPATCH_KEY'
	if ($Gui) {
		# The installer's key page took the key (or chose to keep this account's) and checked it; checked again here.
		if ($PastedKey) {
			$k = Test-PastedKey $PastedKey
			if (-not $k.Ok) { Stop-Setup "Not ready yet. $($k.Text)" 1 'badkey' }
			$DispatchKey = $PastedKey
		} elseif ($oldKey -or ($Quiet -and $EnvKey)) {
			# The installer's /S (quiet): this account's key when Dispatch still takes it, else the environment's.
			$k = if ($oldKey) { Check-Key $oldKey } else { @{ Ok = $false } }
			if ($k.Ok) {
				$DispatchKey = $oldKey
			} elseif ($Quiet -and $EnvKey) {
				$k = Test-PastedKey $EnvKey
				if (-not $k.Ok) { Stop-Setup "Not ready yet. DISPATCH_KEY from the environment didn't work.`n$($k.Text)" 1 'badkey' }
				$DispatchKey = $EnvKey
			} else {
				Stop-Setup "Not ready yet. The Dispatch key this Windows account has doesn't work any more.`n$($k.Text)" 1 'badkey'
			}
		} else {
			Stop-Setup "No key, so nothing more was changed. Make a key on your Dispatch home, then run this setup again:`n  $HomePage" 1 'nokey'
		}
		$Computer = "$($k.Who.agent)"; $DispatchUser = "$($k.Who.user)"
		Ok $k.Text
	} else {
		if ($oldKey) {
			$k = Check-Key $oldKey
			if ($k.Ok) {
				Ok "This Windows account already has a Dispatch key that works. $($k.Text)"
				$keep = $true
				if (-not $Check -and -not $Quiet) {
					$answer = (Read-Host '  Press Enter to keep it, or type new and press Enter to paste another').Trim().ToLowerInvariant()
					$keep = ($answer -ne 'new')
				}
				if ($keep) { $DispatchKey = $oldKey; $Computer = "$($k.Who.agent)"; $DispatchUser = "$($k.Who.user)" }
			} else {
				Warn "The Dispatch key saved on this Windows account doesn't work any more:"
				foreach ($line in ($k.Text -split "`n")) { Warn $line }
			}
		}
		if (-not $DispatchKey -and $Quiet -and -not $Check) {
			if (-not $EnvKey) { Stop-Setup "No key, so nothing more was changed. Asking nothing, setup uses the key this Windows account has, else DISPATCH_KEY from the environment, and neither is there.`nMake a key on your Dispatch home and set DISPATCH_KEY to it: $HomePage" 1 'nokey' }
			$k = Test-PastedKey $EnvKey
			if (-not $k.Ok) { Stop-Setup "DISPATCH_KEY from the environment didn't work, so nothing more was changed.`n$($k.Text)" 1 'badkey' }
			$DispatchKey = $EnvKey; $Computer = "$($k.Who.agent)"; $DispatchUser = "$($k.Who.user)"
			Ok "Using DISPATCH_KEY from the environment. $($k.Text)"
		}
		if (-not $DispatchKey) {
			if ($Check) {
				Would "ask for your Dispatch key (made on your Dispatch home, $HomePage) and check it with Dispatch."
			} else {
				$got = Ask-Key
				if (-not $got) { Stop-Setup "No key, so nothing more was changed. Make a key on your Dispatch home, then run this file again:`n  $HomePage" 1 'nokey' }
				$DispatchKey = $got.Key; $Computer = "$($got.Who.agent)"; $DispatchUser = "$($got.Who.user)"
				Ok $got.Text
			}
		}
	}
	if ($Check) {
		Note "Would save the Dispatch address (DISPATCH_SITE): $DispatchSite"
	} else {
		Set-UserVar 'DISPATCH_KEY' $DispatchKey
		Set-UserVar 'DISPATCH_SITE' $DispatchSite
		$env:DISPATCH_KEY = $DispatchKey
		$env:DISPATCH_SITE = $DispatchSite
		if ($oldKey -and ($oldKey -cne $DispatchKey)) { Ok 'Replaced the Dispatch key saved on this Windows account with the one you pasted (DISPATCH_KEY).' }
		else { Ok 'Saved your Dispatch key for this Windows account only (DISPATCH_KEY). It is never shown.' }
		Ok "Saved the Dispatch address (DISPATCH_SITE): $DispatchSite"
	}

	# 4. The dispatch server in Claude Code, for this user. The key and the agent name come from the environment;
	# ${DISPATCH_AGENT:-} is empty when no name is set, so the session goes by the key's name, with no warning.
	Step 'Step 4 of 6: connecting Claude Code to Dispatch'
	if ($Check) {
		$have = Read-McpUrl
		if ($have -eq '') { Would "add the dispatch server ($DispatchMcpUrl) to Claude Code for this Windows account." }
		elseif ($null -eq $have) { Would "add the dispatch server ($DispatchMcpUrl) to Claude Code, replacing any it has for this Windows account." }
		else { Would "replace Claude Code's dispatch server ($have now) with $DispatchMcpUrl" }
		if (-not $claude) { Note "Would write it into $ClaudeJson itself, since the claude command isn't installed." }
		if (Test-Path -LiteralPath $ClaudeJson) { Note "Would first keep a copy of $ClaudeJson as $ClaudeJson.before-dispatch-setup-$Today" }
	} else {
		$backup = "$ClaudeJson.before-dispatch-setup-$Today"
		if ((Test-Path -LiteralPath $ClaudeJson) -and -not (Test-Path -LiteralPath $backup)) {
			Copy-Item -LiteralPath $ClaudeJson -Destination $backup
			Note "Kept a copy of Claude Code's settings first: $backup"
		}
		# Named dsp: the Claude app won't load a server named dispatch, since it reserves the name (DSP-145).
		if ($claude) {
			Run-Native $claude.Path @('mcp', 'remove', 'dispatch', '--scope', 'user') | Out-Null
			Run-Native $claude.Path @('mcp', 'remove', 'dsp', '--scope', 'user') | Out-Null
			$r = Run-Native $claude.Path @('mcp', 'add', '--transport', 'http', '--scope', 'user', 'dsp', $DispatchMcpUrl,
				'--header', 'Authorization: Basic ${DISPATCH_KEY}', '--header', 'X-Dispatch-Agent: ${DISPATCH_AGENT:-}')
			if ($r.Code -ne 0) { throw "Claude Code didn't add the dispatch server: $($r.Out)" }
			Ok 'Added the dispatch server to Claude Code, for this Windows account.'
		} else {
			# The same entry the claude command writes, put into its settings file directly.
			$done = Set-DispatchServer $false
			if ($done -eq 'same') { Ok "Claude Code's settings already have the dispatch server ($ClaudeJson)." }
			else { Ok "Added the dispatch server to Claude Code's settings ($ClaudeJson), for this Windows account." }
		}
	}

	# 5. The skill
	Step 'Step 5 of 6: the Dispatch skill (how Claude works with Dispatch)'
	foreach ($name in ($SkillFiles + 'dispatch-watch')) {
		$f = Join-Path $SkillDir $name
		if (Same-File $f $name) { Ok "$name is up to date." }
		elseif ($Check) { Would "install $f" }
		else { Write-Payload $f $name; Ok "Installed $f" }
	}

	# 6. The token hook
	Step 'Step 6 of 6: the token hook'
	$hookIn = ((Test-Path -LiteralPath $SettingsFile) -and ([IO.File]::ReadAllText($SettingsFile) -match 'dispatch-tokens\.py'))
	if (-not $python) {
		if ($Check) { Would 'install the token hook once Python 3 is installed.' } else { Warn 'Skipped: it needs Python 3. Run this setup again after installing Python to add it.' }
	} elseif ($Check) {
		if (Same-File $HookFile 'dispatch-tokens.py') { Ok 'dispatch-tokens.py is up to date.' } else { Would "install $HookFile" }
		if ($hookIn) { Would "renew the token hook's entry in $SettingsFile, run by $python" }
		else { Would "add the token hook to $SettingsFile, run by $python (keeping a dated copy of the file first)" }
	} else {
		if (Same-File $HookFile 'dispatch-tokens.py') { Ok 'dispatch-tokens.py is up to date.' }
		else { Write-Payload $HookFile 'dispatch-tokens.py'; Ok "Installed $HookFile" }
		if ((Set-TokenHook $python $false) -eq 'same') {
			Ok "Claude Code's settings already have the token hook ($SettingsFile), run by $python"
		} else {
			Ok "Added the token hook to Claude Code's settings ($SettingsFile), run by $python"
			$kept = Join-Path $ClaudeDir "settings.json.before-dispatch-hook-$Today"
			if (Test-Path -LiteralPath $kept) { Note "The settings as they were: $kept" }
		}
	}

	if (-not $Check) {
		Write-State ([ordered]@{ computer = $Computer; site = $DispatchSite; user = $DispatchUser; python = "$python"; claude = $(if ($claude) { $claude.Path } else { '' }); settings_made = [bool]$settingsMade; claude_json_made = [bool]$claudeJsonMade; set_up = (Get-Date).ToString('s') })
		Add-Result 'computer' $Computer
	}

	# The check: Dispatch takes the key, and Claude Code reaches Dispatch with it.
	Step 'Checking it works'
	if ($DispatchKey) {
		$k = Check-Key $DispatchKey
		if (-not $k.Ok) { Stop-Setup "Not ready yet. $($k.Text)" 1 }
		Ok $k.Text
	} else {
		Would 'check the key with Dispatch once you paste it.'
	}
	if (-not $Check -and $claude) {
		$seen = Claude-Sees $claude.Path
		if ($seen -eq 'connected') { Ok 'Claude Code connects to Dispatch.' }
		elseif ($seen -eq 'failed') { Stop-Setup "Not ready yet. Claude Code couldn't connect to Dispatch at $DispatchMcpUrl.`nCheck this computer's internet connection, then run this setup again to repair it." 1 }
		else { Warn "Couldn't ask Claude Code whether it connects ($seen). Start Claude Code and say hello to find out." }
	} elseif (-not $Check) {
		# No claude command to ask: read the settings file back.
		if ((Read-McpUrl) -cne $DispatchMcpUrl) { Stop-Setup "Not ready yet. Claude Code's settings ($ClaudeJson) don't have the dispatch server after all.`nQuit the Claude app fully, then run this setup again to repair it." 1 }
		Ok "Claude Code's settings have the dispatch server ($ClaudeJson)."
	}

	Say ''
	if ($Check) {
		Say 'Check finished: nothing was changed. Run this file without "check" to set it up.' 'Green'
		exit 0
	}
	$ready = "Ready: open Claude Code (or the Claude app's Code tab) and say hello.`n" +
		"If Claude Code or the Claude app is open now, close it (quit the app fully) and open it again, so it sees your key."
	if (-not $claude) {
		$ready = "Ready: restart the Claude app (quit it fully, not just its window, then open it again),`n" +
			"so it sees Dispatch and your key. Then say hello in its Code tab.`n" +
			"No Claude app yet? Get it from https://claude.ai/download"
	}
	if (-not $python) { $ready += "`nTokens won't be counted until Python 3 is installed and this setup is run again." }
	foreach ($line in ($ready -split "`n")) { Say $line 'Green' }
	if (-not $Gui) { Say 'This file holds no key, so you can keep it: run it again to repair or remove Dispatch.' }
	Write-Result 'ready' $ready
	exit 0
} catch {
	Stop-Setup ("Something went wrong: $($_.Exception.Message)`n" +
		"Run this setup again to repair it. If it happens again, tell the person who runs your Dispatch what it says.") 1
}
