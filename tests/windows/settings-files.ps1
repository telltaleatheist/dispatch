# Tests for how the Windows setup changes Claude Code's settings files without the claude command (DSP-91). Run on
# Windows, in Windows PowerShell 5.1 (the one the installer uses), against the filled-in steps:
#   powershell -NoProfile -ExecutionPolicy Bypass -File settings-files.ps1 <dispatch-setup.ps1> <an empty folder>
# It takes the settings-file functions out of the steps, runs them on files in the folder, and prints one line per
# test; the exit code is the number that failed. It never touches the real ~/.claude.json or settings.json.
param([Parameter(Mandatory = $true)][string]$Steps, [Parameter(Mandatory = $true)][string]$Dir)
$ErrorActionPreference = 'Stop'

$text = [IO.File]::ReadAllText($Steps)
$from = $text.IndexOf("# Claude Code's two settings files")
$to = $text.IndexOf('# Calls whoami with a key')
if ($from -lt 0 -or $to -lt $from) { Write-Output 'FAIL: the settings-file functions are not in the steps'; exit 99 }
. ([ScriptBlock]::Create($text.Substring($from, $to - $from)))

New-Item -ItemType Directory -Force -Path $Dir | Out-Null
$DispatchMcpUrl = 'http://127.0.0.1:9/wp-json/mcp/dispatch'
$ClaudeDir = Join-Path $Dir '.claude'
$ClaudeJson = Join-Path $Dir '.claude.json'
$SettingsFile = Join-Path $ClaudeDir 'settings.json'
$HookFile = Join-Path $ClaudeDir 'hooks\dispatch-tokens.py'
$Today = 'test-day'
$Rest = ''
$Utf8 = New-Object Text.UTF8Encoding($false)
$script:Failed = 0

function Check([string]$Name, [bool]$Ok, [string]$Why = '') {
	if ($Ok) { Write-Output "ok    $Name" } else { Write-Output "FAIL  $Name $Why"; $script:Failed++ }
}
function Put([string]$Path, [string]$Content, [bool]$Bom = $false) {
	New-Item -ItemType Directory -Force -Path (Split-Path -Parent $Path) | Out-Null
	$b = $Utf8.GetBytes($Content)
	if ($Bom) { $b = [byte[]](@(0xEF, 0xBB, 0xBF) + $b) }
	[IO.File]::WriteAllBytes($Path, $b)
}
function Bytes([string]$Path) { return [IO.File]::ReadAllBytes($Path) }
function Text([string]$Path) { return $Utf8.GetString((Bytes $Path)) }
function Same-Bytes($A, $B) { return ([Convert]::ToBase64String($A) -ceq [Convert]::ToBase64String($B)) }
# What changed between two texts: the old and new middles between their common start and end.
function Changed([string]$Old, [string]$New) {
	$i = 0
	while ($i -lt $Old.Length -and $i -lt $New.Length -and $Old[$i] -ceq $New[$i]) { $i++ }
	$j = 0
	while ($j -lt ($Old.Length - $i) -and $j -lt ($New.Length - $i) -and $Old[$Old.Length - 1 - $j] -ceq $New[$New.Length - 1 - $j]) { $j++ }
	return @{ Old = $Old.Substring($i, $Old.Length - $i - $j); New = $New.Substring($i, $New.Length - $i - $j) }
}
function Clean { Remove-Item -LiteralPath $ClaudeJson, $ClaudeDir -Recurse -Force -ErrorAction SilentlyContinue; Get-ChildItem -LiteralPath $Dir -Filter '.claude.json*' -Force | Remove-Item -Force }
function Python-Reads([string]$Path) {
	$py = Get-Command python -CommandType Application -ErrorAction SilentlyContinue | Where-Object { $_.Source -notlike '*WindowsApps*' } | Select-Object -First 1
	if (-not $py) { return $true }
	$old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
	& $py.Source -c "import json,sys; json.load(open(sys.argv[1], encoding='utf-8-sig'))" $Path 2>&1 | Out-Null
	$ErrorActionPreference = $old
	return ($LASTEXITCODE -eq 0)
}

$nl = "`n"
try {
$e = [string][char]0xE9
# Like Omar's file: two project keys that differ only in case, a nested (project) mcpServers, strings holding JSON's
# own punctuation, escapes and a character outside ASCII.
$caseDup = '{' + $nl +
	'  "numStartups": 893,' + $nl +
	'  "projects": {' + $nl +
	'    "C:\\Users\\someone\\Projects\\App": {' + $nl + '      "mcpServers": {},' + $nl + '      "note": "a } b ] c {\" d"' + $nl + '    },' + $nl +
	'    "C:\\Users\\someone\\Projects\\app": {' + $nl + '      "mcpServers": {},' + $nl + "      `"name`": `"caf$e \u00e9`"" + $nl + '    }' + $nl +
	'  },' + $nl +
	'  "tipsHistory": [1, 2.5, -3e2, true, false, null, []]' + $nl +
	'}'

# 1. The case-duplicate file: the server is added at the top level, and nothing else changes.
Clean; Put $ClaudeJson $caseDup
$r = Set-DispatchServer $false
$after = Text $ClaudeJson
$c = Changed $caseDup $after
Check 'case-duplicate keys: added' ($r -eq 'added') $r
Check 'case-duplicate keys: only an insertion' ($c.Old -eq '' -and $c.New.StartsWith(',' + $nl + '  "mcpServers": {' + $nl + '    "dsp": {')) $c.New
Check 'case-duplicate keys: the entry claude mcp add writes' ($after.Contains('"dsp": {' + $nl + '      "type": "http",' + $nl + '      "url": "' + $DispatchMcpUrl + '",' + $nl + '      "headers": {' + $nl + '        "Authorization": "Basic ${DISPATCH_KEY}",' + $nl + '        "X-Dispatch-Agent": "${DISPATCH_AGENT:-}"' + $nl + '      }' + $nl + '    }'))
Check 'case-duplicate keys: read back' ((Read-McpUrl) -ceq $DispatchMcpUrl) (Read-McpUrl)
Check 'case-duplicate keys: Python reads it' (Python-Reads $ClaudeJson)
Check 'case-duplicate keys: no temporary file left' (@(Get-ChildItem -LiteralPath $Dir -Filter '*.tmp' -Force).Count -eq 0)

# 2. Again: nothing to do, the file isn't written.
$before = Bytes $ClaudeJson; $when = (Get-Item $ClaudeJson).LastWriteTimeUtc
Start-Sleep -Milliseconds 50
Check 'repair: same' ((Set-DispatchServer $false) -eq 'same')
Check 'repair: not written' ((Same-Bytes $before (Bytes $ClaudeJson)) -and (Get-Item $ClaudeJson).LastWriteTimeUtc -eq $when)

# 3. Removed: the entry goes, and the mcpServers it was in stays, empty (as claude mcp remove leaves it).
Check 'remove: removed' ((Set-DispatchServer $true) -eq 'removed')
Check 'remove: back to the file plus an empty mcpServers' ((Text $ClaudeJson) -ceq ($caseDup.Substring(0, $caseDup.Length - 2) + ',' + $nl + '  "mcpServers": {}' + $nl + '}')) (Text $ClaudeJson)
Check 'remove again: none' ((Set-DispatchServer $true) -eq 'none')
Check 'remove: read back as none' ((Read-McpUrl) -eq '')

# 4. Other servers: added after them, taken out leaving the file byte for byte as it was; an old address replaced.
$others = '{' + $nl + '  "mcpServers": {' + $nl + '    "a": {' + $nl + '      "type": "stdio",' + $nl + '      "command": "x"' + $nl + '    },' + $nl + '    "b": {}' + $nl + '  },' + $nl + '  "z": 1' + $nl + '}'
Clean; Put $ClaudeJson $others
[void](Set-DispatchServer $false)
$c = Changed $others (Text $ClaudeJson)
Check 'others: added after the last server' ($c.Old -eq '' -and $c.New.StartsWith(',' + $nl + '    "dsp": {' + $nl + '      "type"')) $c.New
[void](Set-DispatchServer $true)
Check 'others: removed, the file as it was' ((Text $ClaudeJson) -ceq $others)
$old = $others.Replace('"b": {}', '"dispatch": {"type": "http", "url": "https://old.example/wp-json/mcp/dispatch"}')
Put $ClaudeJson $old
# Set up before DSP-145, the server named dispatch: replaced by dsp (the Claude app reserves dispatch), not kept beside.
Check 'old name: replaced' ((Set-DispatchServer $false) -eq 'replaced')
Check 'old name: read back' ((Read-McpUrl) -ceq $DispatchMcpUrl)
$t = Text $ClaudeJson
Check 'old name: dsp in, dispatch out, the others kept' ($t.Contains('"dsp": {') -and -not $t.Contains('"dispatch"') -and $t.Contains('"a": {') -and $t.Contains('"Basic ${DISPATCH_KEY}"') -and (Python-Reads $ClaudeJson)) $t
Check 'old name: then the same' ((Set-DispatchServer $false) -eq 'same')
[void](Set-DispatchServer $true)
Check 'old name: removed, the file without either' ((Text $ClaudeJson) -ceq $others.Replace(',' + $nl + '    "b": {}', '')) (Text $ClaudeJson)
$both = $others.Replace('"b": {}', '"dispatch": {"url": "x"},' + $nl + '    "dsp": {"url": "y"}')
Put $ClaudeJson $both
Check 'both names: remove takes out both' ((Set-DispatchServer $true) -eq 'removed' -and -not (Text $ClaudeJson).Contains('"dsp"') -and -not (Text $ClaudeJson).Contains('"dispatch"')) (Text $ClaudeJson)
$first = $others.Replace('"a": {', '"dispatch": {"url": "x"},' + $nl + '    "a": {')
Put $ClaudeJson $first
[void](Set-DispatchServer $true)
Check 'first of three: removed cleanly' ((Text $ClaudeJson) -ceq $others) (Text $ClaudeJson)

# 5. A file on one line stays on one line; Windows line endings and a byte order mark are kept.
$compact = '{"a":1,"mcpServers":{"x":{"type":"stdio"}}}'
Clean; Put $ClaudeJson $compact
[void](Set-DispatchServer $false)
Check 'one line: stays one line' (-not (Text $ClaudeJson).Contains("`n") -and (Text $ClaudeJson).StartsWith('{"a":1,"mcpServers":{"x":{"type":"stdio"},"dsp":{"type":"http"')) (Text $ClaudeJson)
[void](Set-DispatchServer $true)
Check 'one line: removed, as it was' ((Text $ClaudeJson) -ceq $compact) (Text $ClaudeJson)
$crlf = $others.Replace("`n", "`r`n")
Clean; Put $ClaudeJson $crlf $true
[void](Set-DispatchServer $false)
$b = Bytes $ClaudeJson
$t = $Utf8.GetString($b, 3, $b.Length - 3)
Check 'byte order mark kept' ($b[0] -eq 0xEF -and $b[1] -eq 0xBB -and $b[2] -eq 0xBF)
Check 'Windows line endings used' (-not ($t -replace "`r`n", '').Contains("`n") -and $t.Contains('"dsp": {' + "`r`n"))
[void](Set-DispatchServer $true)
Check 'Windows line endings: removed, as it was' (Same-Bytes (Bytes $ClaudeJson) ([byte[]](@(0xEF, 0xBB, 0xBF) + $Utf8.GetBytes($crlf))))

# 6. No file yet: one is made; an escaped address is read; a file that isn't JSON is left alone.
Clean
Check 'no file: added' ((Set-DispatchServer $false) -eq 'added')
Check 'no file: made, readable' ((Read-McpUrl) -ceq $DispatchMcpUrl -and (Python-Reads $ClaudeJson))
Put $ClaudeJson '{"mcpServers":{"dispatch":{"url":"https:\/\/x.example\/a\u0062"}}}'
Check 'escaped address read' ((Read-McpUrl) -ceq 'https://x.example/ab') (Read-McpUrl)
foreach ($bad in @('{"a":1,}', '{"a":1', '{"a" 1}', '[1]', '{"a":tru}', '{"a":x}', '{"a":-}', '{"a":01}', '{"a":"x}', '{"a":1} {}', "{`"a`":`"line`nbreak`"}")) {
	Put $ClaudeJson $bad
	$threw = $false
	try { [void](Set-DispatchServer $false) } catch { $threw = $true }
	Check "not JSON, left alone: $($bad -replace "`n", '\n')" ($threw -and (Text $ClaudeJson) -ceq $bad)
}
Put $ClaudeJson '{"MCPServers":{"dispatch":{"url":"x"}}}'
Check 'a key in other letter case is another key' ((Read-McpUrl) -eq '' -and (Set-DispatchServer $false) -eq 'added' -and (Text $ClaudeJson).StartsWith('{"MCPServers":{"dispatch":{"url":"x"}},"mcpServers":{"dsp":'))
Put $ClaudeJson '{"mcpServers":{},"mcpServers":{}}'
$threw = $false; try { [void](Set-DispatchServer $false) } catch { $threw = $true }
Check 'mcpServers twice: left alone' $threw

# 7. The token hook in settings.json: added after the person's own hooks, the same on repair, and taken out leaving
# the file as it was; a hook from before (another Python) is replaced, not doubled.
$py = 'C:\Users\x\AppData\Local\Programs\Python\Python313\python.exe'
$theirs = '{' + $nl + '  "model": "opus",' + $nl + '  "hooks": {' + $nl + '    "PreToolUse": [{"matcher": "Bash", "hooks": []}],' + $nl + '    "PostToolUse": [' + $nl + '      {' + $nl + '        "matcher": "Edit",' + $nl + '        "hooks": []' + $nl + '      }' + $nl + '    ]' + $nl + '  }' + $nl + '}' + $nl
Clean; Put $SettingsFile $theirs
Check 'hook: added' ((Set-TokenHook $py $false) -eq 'added')
$s = Text $SettingsFile
$c = Changed $theirs $s
# Ours go in after theirs, in two lists now (PreToolUse, DSP-101), so check every line of theirs is still there.
Check 'hook: only insertions after their entries' ((@($theirs -split $nl | Where-Object { $_.Trim() } | ForEach-Object { $s.Contains(($_ -replace '[\]\},]+$', '')) }) -notcontains $false) -and $c.New.StartsWith(',{"matcher":"mcp__(dsp|dispatch)__.*"')) $c.New
# Around compaction too (DSP-104): PreCompact for every compaction, SessionStart only after one.
Check 'hook: PreToolUse, PreCompact, SessionStart and SessionEnd' ($s.Contains('"PreToolUse": [{"matcher": "Bash", "hooks": []},{"matcher":"mcp__(dsp|dispatch)__.*"') -and $s.Contains('"matcher": "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit"') -and ([regex]::Matches($s, 'dispatch-tokens\.py')).Count -eq 5 -and $s.Contains('"SessionEnd": [' + $nl + '      {' + $nl + '        "hooks": [') -and $s.Contains('"PreCompact": [' + $nl + '      {' + $nl + '        "hooks": [') -and $s.Contains('"SessionStart": [' + $nl + '      {' + $nl + '        "matcher": "startup|resume|clear|compact"')) $s
Check 'hook: the command' ($s.Contains('"command": "\"C:/Users/x/AppData/Local/Programs/Python/Python313/python.exe\" \"' + $HookFile.Replace('\', '/') + '\""'))
Check 'hook: a dated copy kept' ((Text (Join-Path $ClaudeDir 'settings.json.before-dispatch-hook-test-day')) -ceq $theirs)
Check 'hook: Python reads it' (Python-Reads $SettingsFile)
$before = Bytes $SettingsFile
Check 'hook repair: same' ((Set-TokenHook $py $false) -eq 'same')
Check 'hook repair: not written' (Same-Bytes $before (Bytes $SettingsFile))
Check 'hook, another Python: added' ((Set-TokenHook 'C:\Python39\python.exe' $false) -eq 'added')
$s = Text $SettingsFile
Check 'hook, another Python: one entry each' (([regex]::Matches($s, 'dispatch-tokens\.py')).Count -eq 5 -and $s.Contains('C:/Python39/python.exe')) $s
Check 'hook remove: removed' ((Set-TokenHook '' $true) -eq 'removed')
Check 'hook remove: the file as it was' ((Text $SettingsFile) -ceq $theirs) (Text $SettingsFile)
Check 'hook remove again: none' ((Set-TokenHook '' $true) -eq 'none')

# 7b. Check-ins over REST (DSP-47): Bash in the matcher only with rest; a repair with neither keeps the choice.
$bash = '"matcher": "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash"'
Clean; Put $SettingsFile $theirs
[void](Set-TokenHook $py $false)
Check 'rest: off by default' (-not (Text $SettingsFile).Contains($bash))
$Rest = 'rest'
Check 'rest: added' ((Set-TokenHook $py $false) -eq 'added')
Check 'rest: Bash in the matcher' ((Text $SettingsFile).Contains($bash) -and (Python-Reads $SettingsFile)) (Text $SettingsFile)
$Rest = ''
Check 'rest, repair with neither: same' ((Set-TokenHook $py $false) -eq 'same')
$Rest = 'no-rest'
Check 'no-rest: added' ((Set-TokenHook $py $false) -eq 'added')
Check 'no-rest: Bash out again' (-not (Text $SettingsFile).Contains($bash))
$Rest = ''
# Installed before DSP-145 with rest: the old matcher still counts as rest, and moves to the one taking both names.
Clean; Put $SettingsFile $theirs
$Rest = 'rest'; [void](Set-TokenHook $py $false); $Rest = ''
Put $SettingsFile ((Text $SettingsFile).Replace('mcp__(dsp|dispatch)__', 'mcp__dispatch__'))
Check 'rest from before: moved, Bash kept' ((Set-TokenHook $py $false) -eq 'added' -and (Text $SettingsFile).Contains($bash) -and -not (Text $SettingsFile).Contains('"mcp__dispatch__')) (Text $SettingsFile)

# 8. Settings with no hooks, or no file at all.
Clean; Put $SettingsFile ('{' + $nl + '  "model": "opus"' + $nl + '}')
[void](Set-TokenHook $py $false)
$s = Text $SettingsFile
Check 'no hooks: hooks added' ($s.StartsWith('{' + $nl + '  "model": "opus",' + $nl + '  "hooks": {' + $nl + '    "PreToolUse": [' + $nl + '      {') -and (Python-Reads $SettingsFile)) $s
Clean
[void](Set-TokenHook $py $false)
Check 'no file: made' ((Python-Reads $SettingsFile) -and (Text $SettingsFile).EndsWith('}' + $nl))
[void](Set-TokenHook '' $true)
Check 'no file, removed: only an empty hooks is left' (((Text $SettingsFile) -replace '\s', '') -eq '{"hooks":{}}') (Text $SettingsFile)

Clean
} catch {
	# A step that stopped the run (it refused to save, say) is a failure too.
	Write-Output "FAIL  stopped: $($_.Exception.Message)"
	$script:Failed++
}
Write-Output "$($script:Failed) failed"
exit $script:Failed
