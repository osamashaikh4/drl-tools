# RMan worker: runs the maintenance steps on one or more DB VMs, one VM after another. Run all starts
# several workers on the same job (config 'parallel'); they share the VMs through claim files.
#
# The DB VMs (Windows Server 2008 R2) are reached without WinRM: programs are started with WMI over
# DCOM (Win32_Process.Create) and files are read and written over the admin shares (\\ip\C$, \\ip\E$).
# rman, sqlplus and ggsci run from a small .cmd file in C:\Windows\Temp on the VM, writing their
# output to a file there, which is followed live from here.
#
# index.php starts this worker detached (through Win32_Process.Create, so it outlives the web request)
# with -Job <file>: a JSON job in the temp folder. The job holds the password, so it is read and
# deleted at once. Progress goes to data\<bcode>.json (status, polled by the page) and data\<bcode>.log.
#
# Steps on each VM, stopping at the first that fails:
#   cleanup   delete the files in <DBB>\<log> and <DBB>\<branch folder> written before yesterday
#             (paths per VM from its setup; skipped on a VM that has no DBB folder)
#   gg        ggsci "info all": the manager and the extracts chosen for the VM must be RUNNING
#   backup    rman: backup database plus archivelog
#   switch    sqlplus / as sysdba: alter system switch logfile
#   obsolete  rman: delete obsolete (answered Y)
#   recycle   empty the recycle bin on every fixed drive
param([Parameter(Mandatory = $true)][string]$Job)

$ErrorActionPreference = 'Stop'
$utf8 = New-Object System.Text.UTF8Encoding($false)

$cfg = [IO.File]::ReadAllText($Job) | ConvertFrom-Json
Remove-Item -LiteralPath $Job -Force -ErrorAction SilentlyContinue

$dataDir = $cfg.dataDir
$cred    = New-Object System.Management.Automation.PSCredential($cfg.user, (ConvertTo-SecureString $cfg.password -AsPlainText -Force))
$script:logFile = $null
$REMOTE_TEMP = 'C:\Windows\Temp'

$STEPS = [ordered]@{
    cleanup  = 'Delete old backup logs'
    gg       = 'GoldenGate manager and extract running'
    backup   = 'RMAN backup database plus archivelog'
    switch   = 'Switch logfile'
    obsolete = 'RMAN delete obsolete'
    recycle  = 'Empty recycle bin'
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

# ---- Reaching a VM --------------------------------------------------------------------------------

# \\ip\X$\rest for a local path X:\rest on the VM. The share is connected with the admin account once.
$script:shares = @{}
function Get-Unc([string]$ip, [string]$path) {
    $letter = $path.Substring(0, 1).ToUpper()
    $root   = '\\' + $ip + '\' + $letter + '$'
    if (-not $script:shares[$root]) {
        $name = 'RM' + $letter + $PID
        New-PSDrive -Name $name -PSProvider FileSystem -Root $root -Credential $cred -Scope Script | Out-Null
        $script:shares[$root] = $name
    }
    return $root + $path.Substring(2)
}

function Close-Shares {
    foreach ($name in @($script:shares.Values)) { Remove-PSDrive -Name $name -Scope Script -Force -ErrorAction SilentlyContinue }
    $script:shares = @{}
}

function New-VmSession([string]$ip) {
    New-CimSession -ComputerName $ip -Credential $cred -SessionOption (New-CimSessionOption -Protocol Dcom) -OperationTimeoutSec 60
}

# Whether a process still runs on the VM; a lost DCOM connection is opened again (up to 10 times in a row).
function Test-VmProcess($vm, [int]$processId) {
    for ($i = 0; ; $i++) {
        try {
            return [bool](Get-CimInstance -CimSession $vm.session -ClassName Win32_Process -Filter "ProcessId=$processId")
        }
        catch {
            if ($i -ge 10) { throw ('Lost the connection to the VM: ' + $_.Exception.Message) }
            Start-Sleep -Seconds 15
            try { Remove-CimSession $vm.session -ErrorAction SilentlyContinue; $vm.session = New-VmSession $vm.ip } catch { }
        }
    }
}

# Runs batch lines on the VM (as a .cmd file, so %ERRORLEVEL% is read after each program finishes),
# logging the output as it is written, until the program ends. Extra files (an rman cmdfile, a sql
# script) are written next to it first. Returns @{ lines; exit }.
function Invoke-VmBatch($vm, [string[]]$batch, [hashtable]$files = @{}) {
    $id   = 'drl-rman-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
    $cmd  = "$REMOTE_TEMP\$id.cmd"
    $out  = "$REMOTE_TEMP\$id.out"
    $made = @()
    try {
        foreach ($name in $files.Keys) {
            $path = "$REMOTE_TEMP\$id-$name"
            [IO.File]::WriteAllText((Get-Unc $vm.ip $path), ($files[$name] -replace '\{dir\}', $REMOTE_TEMP -replace '\{id\}', $id), [Text.Encoding]::ASCII)
            $made += $path
        }
        $text = "@echo off`r`n" + (($batch | ForEach-Object { $_ -replace '\{dir\}', $REMOTE_TEMP -replace '\{id\}', $id }) -join "`r`n") + "`r`necho __EXIT__%ERRORLEVEL%`r`n"
        [IO.File]::WriteAllText((Get-Unc $vm.ip $cmd), $text, [Text.Encoding]::ASCII)
        $made += $cmd, $out

        $p = Invoke-CimMethod -CimSession $vm.session -ClassName Win32_Process -MethodName Create -Arguments @{
            # No quotes: cmd /c would strip them in pairs and break the redirect (C:\Windows\Temp has no spaces).
            CommandLine = 'cmd.exe /c ' + $cmd + ' > ' + $out + ' 2>&1'; CurrentDirectory = $REMOTE_TEMP
        }
        if ($p.ReturnValue -ne 0) { throw ('Could not start the command on the VM (Win32_Process.Create returned ' + $p.ReturnValue + ')') }

        $r = @{ lines = New-Object System.Collections.Generic.List[string]; exit = $null }
        $outUnc  = Get-Unc $vm.ip $out
        $offset  = 0
        $partial = ''
        # Dot-sourced below, so it updates $offset and $partial of this function directly.
        $read = {
            if (Test-Path -LiteralPath $outUnc) {
                $fs = New-Object IO.FileStream($outUnc, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]'ReadWrite, Delete')
                try {
                    if ($fs.Length -gt $offset) {
                        [void]$fs.Seek($offset, [IO.SeekOrigin]::Begin)
                        $buf = New-Object byte[] ($fs.Length - $offset)
                        $n = $fs.Read($buf, 0, $buf.Length)
                        $offset += $n
                        $parts = ($partial + [Text.Encoding]::Default.GetString($buf, 0, $n)) -split "`r?`n"
                        $partial = $parts[-1]
                        if ($parts.Count -gt 1) {
                            foreach ($line in $parts[0..($parts.Count - 2)]) {
                                if ($line -match '^__EXIT__(-?\d+)\s*$') { $r.exit = [int]$Matches[1] }
                                else { $r.lines.Add($line); Write-Log $line -Output }
                            }
                        }
                    }
                }
                finally { $fs.Dispose() }
            }
        }
        while (Test-VmProcess $vm $p.ProcessId) {
            . $read
            Start-Sleep -Seconds 3
        }
        . $read
        if ($partial) {
            if ($partial -match '^__EXIT__(-?\d+)\s*$') { $r.exit = [int]$Matches[1] } else { $r.lines.Add($partial); Write-Log $partial -Output }
        }
        return $r
    }
    finally {
        foreach ($path in $made) { try { [IO.File]::Delete((Get-Unc $vm.ip $path)) } catch { } }
    }
}

function Get-Disks($vm) {
    $want = @($cfg.drives | ForEach-Object { ([string]$_).ToUpper() })
    @(Get-CimInstance -CimSession $vm.session -ClassName Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object {
            if (-not $want.Count -or $want -contains $_.DeviceID.ToUpper()) { [ordered]@{ drive = $_.DeviceID; size = [double]$_.Size; free = [double]$_.FreeSpace } }
        })
}

# ---- Steps (each returns its one-line note, or throws) -----------------------------------------

# Files directly inside <DBB>\<log> and <DBB>\<branch folder> (the VM's setup, e.g. E:\DBB\log + Main) last
# written before yesterday are deleted; today's and yesterday's stay. Deeper folders are not touched.
# Done over the admin share; the dates are compared with the VM's own clock.
function Step-Cleanup($vm) {
    if (-not $vm.dbb) { return 'No DBB folder on this VM: nothing to clean' }
    if (-not $vm.folder -or -not $vm.log) { throw 'Branch folder or log folder not set for this VM' }
    $root = Get-Unc $vm.ip $vm.dbb
    if (-not (Test-Path -LiteralPath $root)) { throw ($vm.dbb + ' does not exist on the VM') }
    $vmNow    = (Get-CimInstance -CimSession $vm.session -ClassName Win32_OperatingSystem).LocalDateTime
    $keepFrom = $vmNow.Date.AddDays(-1)
    Write-Log ('Keeping files written since ' + $keepFrom.ToString('yyyy-MM-dd') + ' 00:00 (VM time)') -Output
    $keepExt = @($cfg.keepExt)
    $total = 0; $bytes = 0; $failed = 0
    foreach ($name in @($vm.log, $vm.folder)) {
        $dir = Join-Path $root $name
        $shown = $vm.dbb.TrimEnd('\') + '\' + $name
        if (-not (Test-Path -LiteralPath $dir -PathType Container)) { throw ($shown + ' does not exist on the VM') }
        $files = @(Get-ChildItem -LiteralPath $dir -Force | Where-Object { -not $_.PSIsContainer })
        $old   = @($files | Where-Object { $_.LastWriteTime -lt $keepFrom -and $keepExt -notcontains $_.Extension.ToLower() })
        $n = 0; $b = 0
        foreach ($f in $old) {
            try {
                [IO.File]::Delete($f.FullName)
                $n++; $b += $f.Length
                Write-Log ('  deleted ' + $f.Name + '  (' + $f.LastWriteTime.ToString('yyyy-MM-dd HH:mm') + ', ' + ('{0:N1}' -f ($f.Length / 1MB)) + ' MB)') -Output
            }
            catch {
                $failed++
                Write-Log ('  could not delete ' + $f.Name + ': ' + $_.Exception.Message) -Output
            }
        }
        Write-Log ($shown + ': ' + $n + ' deleted (' + ('{0:N1}' -f ($b / 1MB)) + ' MB), ' + ($files.Count - $n) + ' kept') -Output
        $total += $n; $bytes += $b
    }
    $note = '' + $total + ' file(s) deleted, ' + ('{0:N1}' -f ($bytes / 1GB)) + ' GB freed'
    if ($failed) { $note += ', ' + $failed + ' could not be deleted' }
    return $note
}

function Step-GoldenGate($vm) {
    $dir = ([string]$vm.ggsci).TrimEnd('\')
    if (-not $dir) { throw 'GoldenGate folder not set for this VM' }
    if (-not (Test-Path -LiteralPath (Get-Unc $vm.ip "$dir\ggsci.exe"))) { throw "$dir\ggsci.exe not found" }
    $r = Invoke-VmBatch $vm @("cd /d `"$dir`"", 'echo info all | ggsci.exe')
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
    # Only the extracts chosen for this VM on the page must run; others (e.g. one stopped for years) are not checked.
    $required = @($vm.extracts | ForEach-Object { ([string]$_).ToUpper() })
    if (-not $required.Count) { throw 'No extracts chosen for this VM' }
    $problems = @()
    foreach ($name in $required) {
        $found = @($extracts | Where-Object { $_[0].ToUpper() -eq $name })
        if (-not $found.Count) { $problems += "$name not in info all" }
        elseif ($found[0][1] -ne 'RUNNING') { $problems += "$name $($found[0][1])" }
    }
    if ($problems.Count) { throw ('Extract not running: ' + ($problems -join ', ')) }
    $ignored = @($extracts | Where-Object { $required -notcontains $_[0].ToUpper() } | ForEach-Object { $_[0] + ' ' + $_[1] })
    return 'Manager and ' + ($required -join ', ') + ' running' + $(if ($ignored.Count) { ' (not checked: ' + ($ignored -join ', ') + ')' } else { '' })
}

function Assert-Rman($r, [string]$what) {
    $failed = $r.exit -ne 0 -or ($r.lines | Where-Object { $_ -match 'ERROR MESSAGE STACK FOLLOWS' })
    if ($failed) {
        # RMAN-00571 / RMAN-00569 are only the "ERROR MESSAGE STACK FOLLOWS" banner; the real error comes after.
        $err = @($r.lines | Where-Object { $_ -match '^\s*(RMAN|ORA)-\d+' -and $_ -notmatch 'RMAN-0057[01]|RMAN-00569' } | ForEach-Object { $_.Trim() } | Select-Object -First 3) -join ' / '
        throw ($what + ' failed (exit code ' + $r.exit + ')' + $(if ($err) { ': ' + $err } else { '' }))
    }
}

function Invoke-Rman($vm, [string]$commands) {
    Invoke-VmBatch $vm @('rman target / cmdfile="{dir}\{id}-cmd.rcv"') @{ 'cmd.rcv' = $commands }
}

function Step-Backup($vm) {
    $started = Get-Date
    # Archived logs deleted from disk are marked expired first, or the backup stops at them.
    $r = Invoke-Rman $vm "crosscheck archivelog all;`r`nbackup database plus archivelog;`r`n"
    Assert-Rman $r 'Backup'
    return 'Backup completed in ' + [int]((Get-Date) - $started).TotalMinutes + ' min'
}

function Step-Switch($vm) {
    $r = Invoke-VmBatch $vm @('sqlplus -S -L "/ as sysdba" @"{dir}\{id}-switch.sql"') @{
        'switch.sql' = "whenever sqlerror exit failure`r`nalter system switch logfile;`r`nexit`r`n"
    }
    $err = @($r.lines | Where-Object { $_ -match '\b(ORA|SP2)-\d+' } | Select-Object -First 2) -join ' / '
    if ($r.exit -ne 0 -or $err -or -not ($r.lines | Where-Object { $_ -match 'System altered' })) {
        throw ('Switch logfile failed (exit code ' + $r.exit + ')' + $(if ($err) { ': ' + $err } else { '' }))
    }
    return 'System altered'
}

function Step-Obsolete($vm) {
    # Backups deleted from disk are marked expired first, so delete obsolete does not stop at them.
    $r = Invoke-Rman $vm "crosscheck backup;`r`ndelete noprompt obsolete;`r`n"
    Assert-Rman $r 'Delete obsolete'
    if (@($r.lines | Where-Object { $_ -match 'no obsolete backups found' }).Count) { return 'No obsolete backups found' }
    $deleted = @($r.lines | Where-Object { $_ -match 'Deleted (\d+) objects' } | ForEach-Object { [int]($_ -replace '\D', '') } | Measure-Object -Sum).Sum
    return '' + [int]$deleted + ' obsolete object(s) deleted'
}

# Empties the recycle bin of every user on every fixed drive: X:\$Recycle.Bin is removed on the VM
# (rd /s /q) and Windows creates it again when needed. Files still in use stay and are only reported.
function Step-RecycleBin($vm) {
    $free = {
        $h = @{}
        Get-CimInstance -CimSession $vm.session -ClassName Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object { $h[$_.DeviceID] = [double]$_.FreeSpace }
        $h
    }
    $before = & $free
    $batch  = @($before.Keys | Sort-Object | ForEach-Object { 'if exist ' + $_ + '\$Recycle.Bin rd /s /q ' + $_ + '\$Recycle.Bin' })
    if (-not $batch.Count) { return 'No fixed drives found' }
    $r = Invoke-VmBatch $vm $batch
    $after = & $free
    $freed = 0
    foreach ($d in $before.Keys) { if ($after.ContainsKey($d)) { $freed += [Math]::Max([double]0, [double]($after[$d] - $before[$d])) } }
    $note = 'Emptied on ' + (@($before.Keys | Sort-Object) -join ', ') + ', about ' + ('{0:N1}' -f ($freed / 1GB)) + ' GB freed'
    $left = @($r.lines | Where-Object { $_.Trim() }).Count
    if ($left) { $note += ' (' + $left + ' message(s), some items may be in use)' }
    return $note
}

$RUN = @{ cleanup = 'Step-Cleanup'; gg = 'Step-GoldenGate'; backup = 'Step-Backup'; switch = 'Step-Switch'; obsolete = 'Step-Obsolete'; recycle = 'Step-RecycleBin' }

# ---- One VM -------------------------------------------------------------------------------------

function Invoke-Vm($vmInfo) {
    $st = [ordered]@{
        job = $cfg.id; bcode = $vmInfo.bcode; name = $vmInfo.name; ip = $vmInfo.ip; by = $cfg.by
        state = 'running'; step = $null; pid = $PID; queued = $null; started = (Now); ended = $null; error = $null
        diskBefore = $null; diskAfter = $null; steps = @()
    }
    foreach ($key in $STEPS.Keys) {
        $st.steps += [ordered]@{ key = $key; name = $STEPS[$key]; state = 'pending'; started = $null; ended = $null; note = $null }
    }
    $script:logFile = Join-Path $dataDir ($vmInfo.bcode + '.log')
    Retry { [IO.File]::WriteAllText($script:logFile, '', $utf8) }
    Save-Status $st
    Write-Log ('RMan on ' + $vmInfo.bcode + ' ' + $vmInfo.name + ' (' + $vmInfo.ip + '), cleanup ' + $(if ($vmInfo.dbb) { $vmInfo.dbb + '\' + $vmInfo.log + ' + ' + $vmInfo.folder } else { 'skipped (no DBB)' }) + ', GoldenGate ' + $vmInfo.ggsci + ', started by ' + $cfg.by)

    $vm = @{
        ip = $vmInfo.ip; dbb = [string]$vmInfo.dbb; log = [string]$vmInfo.log; folder = [string]$vmInfo.folder
        ggsci = [string]$vmInfo.ggsci; extracts = @($vmInfo.extracts); session = $null
    }
    try {
        Write-Log 'Connecting (WMI and admin shares)...'
        $vm.session = New-VmSession $vm.ip
        [void](Get-Unc $vm.ip 'C:\')
        try { $st.diskBefore = @(Get-Disks $vm) } catch { }
        Write-Log 'Connected'

        foreach ($s in $st.steps) {
            $st.step = $s.key
            $s.state = 'running'
            $s.started = Now
            Save-Status $st
            Write-Log ''
            Write-Log ('== ' + $s.name + ' ==')
            try {
                $s.note = [string](& $RUN[$s.key] $vm)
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
        if ($vm.session) {
            try { $st.diskAfter = @(Get-Disks $vm) } catch { }
            Remove-CimSession $vm.session -ErrorAction SilentlyContinue
        }
        Close-Shares
        $st.step = $null
        $st.ended = Now
        Save-Status $st
        $script:logFile = $null
    }
}

# ---- Main: the VMs of the job, in order; a VM no longer queued for this job (cancelled) is skipped.

# Several workers may share one job (parallel runs): each VM is claimed by creating data\claim-<job>-<bcode>
# (CreateNew fails when another worker has it), so every VM runs once. The claim is dropped after the
# run; by then the VM's status is no longer "queued", so no other worker takes it again.
try {
    foreach ($vmInfo in @($cfg.vms)) {
        $claim = Join-Path $dataDir ('claim-' + $cfg.id + '-' + $vmInfo.bcode)
        try { $fs = [IO.File]::Open($claim, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write); $fs.Dispose() } catch { continue }
        try {
            $cur = Read-Status $vmInfo.bcode
            if ($cur -and $cur.state -eq 'queued' -and $cur.job -eq $cfg.id) {
                Invoke-Vm $vmInfo
            }
        }
        finally { Remove-Item -LiteralPath $claim -Force -ErrorAction SilentlyContinue }
    }
}
catch {
    [IO.File]::AppendAllText((Join-Path $dataDir 'worker-error.log'), (Now) + ' job ' + $cfg.id + ': ' + $_.Exception.Message + "`r`n", $utf8)
}
finally {
    Remove-Item -LiteralPath (Join-Path $dataDir ('job-' + $cfg.id + '-' + $PID + '.pid')) -Force -ErrorAction SilentlyContinue
}
