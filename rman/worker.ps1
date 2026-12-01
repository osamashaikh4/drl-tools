# RMan worker: runs the maintenance steps on one or more DB VMs over WinRM, one VM after another.
#
# index.php starts it detached (through Win32_Process.Create, so it outlives the web request and the
# IIS worker process) with -Job <file>: a JSON job in the temp folder. The job holds the password, so
# it is read and deleted at once. Progress goes to data\<bcode>.json (status, polled by the page) and
# data\<bcode>.log (everything rman, sqlplus and ggsci printed).
#
# Steps on each VM, stopping at the first that fails:
#   cleanup   delete the files in every subfolder of E:\ddb older than yesterday
#   gg        ggsci "info all": the manager and every extract must be RUNNING
#   backup    rman: backup database plus archivelog
#   switch    sqlplus / as sysdba: alter system switch logfile
#   obsolete  rman: delete obsolete (answered Y)
param([Parameter(Mandatory = $true)][string]$Job)

$ErrorActionPreference = 'Stop'
$utf8 = New-Object System.Text.UTF8Encoding($false)

$cfg = [IO.File]::ReadAllText($Job) | ConvertFrom-Json
Remove-Item -LiteralPath $Job -Force -ErrorAction SilentlyContinue

$dataDir = $cfg.dataDir
$cred    = New-Object System.Management.Automation.PSCredential($cfg.user, (ConvertTo-SecureString $cfg.password -AsPlainText -Force))
$script:logFile = $null

$STEPS = [ordered]@{
    cleanup  = 'Delete old backup logs'
    gg       = 'GoldenGate manager and extract running'
    backup   = 'RMAN backup database plus archivelog'
    switch   = 'Switch logfile'
    obsolete = 'RMAN delete obsolete'
}

function Now { (Get-Date).ToString('yyyy-MM-dd HH:mm:ss') }

# File writes are retried a few times: the page may be reading the file at that moment.
function Retry([scriptblock]$action) {
    for ($i = 0; ; $i++) {
        try { & $action; return } catch { if ($i -ge 20) { throw } Start-Sleep -Milliseconds 100 }
    }
}

function Write-Log([string]$text, [switch]$Output) {
    if (-not $script:logFile) { return }
    $line = if ($Output) { '    ' + $text } else { '[' + (Get-Date).ToString('HH:mm:ss') + '] ' + $text }
    Retry { [IO.File]::AppendAllText($script:logFile, $line + "`r`n", $utf8) }
}

function Read-Status([string]$bcode) {
    $file = Join-Path $dataDir ($bcode + '.json')
    if (-not (Test-Path -LiteralPath $file)) { return $null }
    $script:text = $null
    Retry { $script:text = [IO.File]::ReadAllText($file) }
    try { return $script:text | ConvertFrom-Json } catch { return $null }
}

function Save-Status($st) {
    $file = Join-Path $dataDir ($st.bcode + '.json')
    $tmp  = $file + '.' + $PID + '.tmp'
    $json = $st | ConvertTo-Json -Depth 6
    Retry { [IO.File]::WriteAllText($tmp, $json, $utf8) }
    Retry { Move-Item -LiteralPath $tmp -Destination $file -Force }
}

# Runs a script block on the VM, logging every line it prints. Lines "__EXIT__<n>" and "__NOTE__<text>"
# are markers, not output: the exit code of the native program and a one-line summary of the step.
function Invoke-OnVm($session, [scriptblock]$block, [object[]]$arguments) {
    $r = @{ lines = New-Object System.Collections.Generic.List[string]; exit = $null; note = $null }
    Invoke-Command -Session $session -ScriptBlock $block -ArgumentList $arguments | ForEach-Object {
        $line = [string]$_
        if ($line -match '^__EXIT__(-?\d+)\s*$') { $r.exit = [int]$Matches[1] }
        elseif ($line -match '^__NOTE__(.*)$') { $r.note = $Matches[1] }
        else { $r.lines.Add($line); Write-Log $line -Output }
    }
    return $r
}

# ---- What runs on the VM (kept PowerShell 2 compatible) ----------------------------------------

$DISKS = {
    Get-WmiObject Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object { $_.DeviceID + '|' + $_.Size + '|' + $_.FreeSpace }
}

# Files directly inside each subfolder of $root (log, the branch folder, ...) last written before
# yesterday are deleted; today's and yesterday's stay. Deeper folders are not touched.
$CLEANUP = {
    param($root, $keepExt)
    $ErrorActionPreference = 'Stop'
    if (-not (Test-Path -LiteralPath $root)) { throw "$root does not exist" }
    $keepFrom = (Get-Date).Date.AddDays(-1)
    'Keeping files written since ' + $keepFrom.ToString('yyyy-MM-dd') + ' 00:00'
    $total = 0; $bytes = 0; $failed = 0
    foreach ($dir in @(Get-ChildItem -LiteralPath $root -Force | Where-Object { $_.PSIsContainer })) {
        $files = @(Get-ChildItem -LiteralPath $dir.FullName -Force | Where-Object { -not $_.PSIsContainer })
        $old   = @($files | Where-Object { $_.LastWriteTime -lt $keepFrom -and $keepExt -notcontains $_.Extension.ToLower() })
        $n = 0; $b = 0
        foreach ($f in $old) {
            try {
                Remove-Item -LiteralPath $f.FullName -Force
                $n++; $b += $f.Length
                '  deleted ' + $f.Name + '  (' + $f.LastWriteTime.ToString('yyyy-MM-dd HH:mm') + ', ' + ('{0:N1}' -f ($f.Length / 1MB)) + ' MB)'
            }
            catch {
                $failed++
                '  could not delete ' + $f.Name + ': ' + $_.Exception.Message
            }
        }
        $dir.FullName + ': ' + $n + ' deleted (' + ('{0:N1}' -f ($b / 1MB)) + ' MB), ' + ($files.Count - $n) + ' kept'
        $total += $n; $bytes += $b
    }
    $note = '' + $total + ' file(s) deleted, ' + ('{0:N1}' -f ($bytes / 1GB)) + ' GB freed'
    if ($failed) { $note += ', ' + $failed + ' could not be deleted' }
    '__NOTE__' + $note
}

$GGSCI = {
    param($dir)
    $exe = Join-Path $dir 'ggsci.exe'
    if (-not (Test-Path -LiteralPath $exe)) { throw "$exe not found" }
    Set-Location -LiteralPath $dir
    'info all' | & $exe 2>&1 | ForEach-Object { [string]$_ }
    '__EXIT__' + $LASTEXITCODE
}

# rman target / with the commands in a temporary cmdfile; the output streams back line by line.
$RMAN = {
    param($commands)
    $file = Join-Path $env:TEMP ('drl-rman-' + [guid]::NewGuid().ToString() + '.rcv')
    [IO.File]::WriteAllText($file, $commands)
    try {
        & rman target / "cmdfile='$file'" 2>&1 | ForEach-Object { [string]$_ }
        '__EXIT__' + $LASTEXITCODE
    }
    finally { Remove-Item -LiteralPath $file -Force -ErrorAction SilentlyContinue }
}

$SQLPLUS = {
    param($sql)
    $sql | & sqlplus -S -L '/ as sysdba' 2>&1 | ForEach-Object { [string]$_ }
    '__EXIT__' + $LASTEXITCODE
}

# ---- Steps (each returns its one-line note, or throws) -----------------------------------------

function Step-Cleanup($session) {
    $r = Invoke-OnVm $session $CLEANUP @($cfg.ddbDir, @($cfg.keepExt))
    return $r.note
}

function Step-GoldenGate($session) {
    $r = Invoke-OnVm $session $GGSCI @($cfg.ggsciDir)
    $manager = $null
    $extracts = @()
    foreach ($line in $r.lines) {
        if ($line -match '\b(MANAGER|EXTRACT)\s+(RUNNING|STOPPED|ABENDED|STARTING|STOPPING)\b\s*(\S*)') {
            if ($Matches[1] -eq 'MANAGER') { $manager = $Matches[2] }
            else { $extracts += , @($Matches[3], $Matches[2]) }
        }
    }
    if (-not $manager) { throw 'No MANAGER line in the info all output' }
    if ($manager -ne 'RUNNING') { throw "Manager is $manager" }
    if (-not $extracts.Count) { throw 'No EXTRACT in the info all output' }
    $down = @($extracts | Where-Object { $_[1] -ne 'RUNNING' } | ForEach-Object { $_[0] + ' ' + $_[1] })
    if ($down.Count) { throw ('Extract not running: ' + ($down -join ', ')) }
    return 'Manager and ' + $extracts.Count + ' extract(s) running (' + (($extracts | ForEach-Object { $_[0] }) -join ', ') + ')'
}

function Assert-Rman($r, [string]$what) {
    $failed = $r.exit -ne 0 -or ($r.lines | Where-Object { $_ -match 'ERROR MESSAGE STACK FOLLOWS' })
    if ($failed) {
        $err = @($r.lines | Where-Object { $_ -match '^(RMAN|ORA)-\d+' } | Select-Object -First 3) -join ' / '
        throw ($what + ' failed (exit code ' + $r.exit + ')' + $(if ($err) { ': ' + $err } else { '' }))
    }
}

function Step-Backup($session) {
    $started = Get-Date
    # Archived logs deleted from disk (step 1) are marked expired first, or the backup stops at them.
    $r = Invoke-OnVm $session $RMAN @("crosscheck archivelog all;`r`nbackup database plus archivelog;`r`n")
    Assert-Rman $r 'Backup'
    return 'Backup completed in ' + [int]((Get-Date) - $started).TotalMinutes + ' min'
}

function Step-Switch($session) {
    $r = Invoke-OnVm $session $SQLPLUS @("whenever sqlerror exit failure`r`nalter system switch logfile;`r`nexit`r`n")
    $err = @($r.lines | Where-Object { $_ -match '\b(ORA|SP2)-\d+' } | Select-Object -First 2) -join ' / '
    if ($r.exit -ne 0 -or $err -or -not ($r.lines | Where-Object { $_ -match 'System altered' })) {
        throw ('Switch logfile failed (exit code ' + $r.exit + ')' + $(if ($err) { ': ' + $err } else { '' }))
    }
    return 'System altered'
}

function Step-Obsolete($session) {
    # Backups deleted from disk are marked expired first, so delete obsolete does not stop at them.
    $r = Invoke-OnVm $session $RMAN @("crosscheck backup;`r`ndelete noprompt obsolete;`r`n")
    Assert-Rman $r 'Delete obsolete'
    $deleted = @($r.lines | Where-Object { $_ -match 'Deleted (\d+) objects' } | ForEach-Object { [int]($_ -replace '\D', '') } | Measure-Object -Sum).Sum
    if (@($r.lines | Where-Object { $_ -match 'no obsolete backups found' }).Count) { return 'No obsolete backups found' }
    return '' + [int]$deleted + ' obsolete object(s) deleted'
}

$RUN = @{ cleanup = 'Step-Cleanup'; gg = 'Step-GoldenGate'; backup = 'Step-Backup'; switch = 'Step-Switch'; obsolete = 'Step-Obsolete' }

function Get-Disks($session) {
    $want = @($cfg.drives | ForEach-Object { ([string]$_).ToUpper() })
    @(Invoke-Command -Session $session -ScriptBlock $DISKS | ForEach-Object {
            $p = ([string]$_).Split('|')
            if (-not $want.Count -or $want -contains $p[0].ToUpper()) { [ordered]@{ drive = $p[0]; size = [double]$p[1]; free = [double]$p[2] } }
        })
}

# ---- One VM -------------------------------------------------------------------------------------

function Invoke-Vm($vm) {
    $st = [ordered]@{
        job = $cfg.id; bcode = $vm.bcode; name = $vm.name; ip = $vm.ip; by = $cfg.by
        state = 'running'; step = $null; pid = $PID; queued = $null; started = (Now); ended = $null; error = $null
        diskBefore = $null; diskAfter = $null; steps = @()
    }
    foreach ($key in $STEPS.Keys) {
        $st.steps += [ordered]@{ key = $key; name = $STEPS[$key]; state = 'pending'; started = $null; ended = $null; note = $null }
    }
    $script:logFile = Join-Path $dataDir ($vm.bcode + '.log')
    Retry { [IO.File]::WriteAllText($script:logFile, '', $utf8) }
    Save-Status $st
    Write-Log ('RMan on ' + $vm.bcode + ' ' + $vm.name + ' (' + $vm.ip + '), started by ' + $cfg.by)

    $session = $null
    try {
        Write-Log 'Connecting over WinRM...'
        $session = New-PSSession -ComputerName $vm.ip -Credential $cred -Authentication Negotiate -SessionOption (New-PSSessionOption -OpenTimeout 20000)
        try { $st.diskBefore = @(Get-Disks $session) } catch { }
        Write-Log 'Connected'

        foreach ($s in $st.steps) {
            $st.step = $s.key
            $s.state = 'running'
            $s.started = Now
            Save-Status $st
            Write-Log ''
            Write-Log ('== ' + $s.name + ' ==')
            try {
                $s.note = [string](& $RUN[$s.key] $session)
                $s.state = 'done'
                Write-Log ('OK: ' + $s.note)
            }
            catch {
                $s.state = 'failed'
                $s.note = $_.Exception.Message
                throw
            }
            finally {
                $s.ended = Now
                Save-Status $st
            }
        }
        $st.state = 'done'
        Write-Log ''
        Write-Log 'All steps completed'
    }
    catch {
        $st.state = 'failed'
        $st.error = $_.Exception.Message
        Write-Log ''
        Write-Log ('FAILED: ' + $st.error)
    }
    finally {
        if ($session) {
            try { $st.diskAfter = @(Get-Disks $session) } catch { }
            Remove-PSSession $session -ErrorAction SilentlyContinue
        }
        $st.step = $null
        $st.ended = Now
        Save-Status $st
        $script:logFile = $null
    }
}

# ---- Main: the VMs of the job, in order; a VM no longer queued for this job (cancelled) is skipped.

try {
    foreach ($vm in @($cfg.vms)) {
        $cur = Read-Status $vm.bcode
        if ($cur -and $cur.state -eq 'queued' -and $cur.job -eq $cfg.id) {
            Invoke-Vm $vm
        }
    }
}
catch {
    [IO.File]::AppendAllText((Join-Path $dataDir 'worker-error.log'), (Now) + ' job ' + $cfg.id + ': ' + $_.Exception.Message + "`r`n", $utf8)
}
finally {
    Remove-Item -LiteralPath (Join-Path $dataDir ('job-' + $cfg.id + '.pid')) -Force -ErrorAction SilentlyContinue
}
