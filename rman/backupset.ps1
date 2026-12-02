# Backups panel of one DB VM; called by index.php. Prints one JSON object.
#  - Lists the day folders of its RMAN backup sets (X:\app\<user>\flash_recovery_area\<DB>\BACKUPSET\YYYY_MM_DD)
#    and its recovery area limit and use (v$recovery_file_dest, the "show parameter db_recovery" values).
#  - On request deletes chosen day folders over the admin share, then runs rman "crosscheck backup" and
#    "delete noprompt expired backup" so the control file forgets the deleted pieces. The newest day folder
#    that holds backup pieces is never deleted: it is the latest backup.
#  - On request raises the recovery area limit: alter system set db_recovery_file_dest_size=<n>G scope=both.
# rman and sqlplus run on the VM from a .cmd file started with WMI over DCOM; output is read over the share.
#   RM_HOST, RM_USER, RM_PASS  VM and admin account (through the environment, never on a command line)
#   RM_BACKUPSET               BACKUPSET folder already saved for the VM ('' = find it)
#   RM_DELETE                  day folders to delete, comma separated ('' = none)
#   RM_FRA_GB                  new recovery area limit in GB ('' = leave it)
#   RM_MODE                    'fra' = only read the recovery area (no backup set listing)
$ErrorActionPreference = 'Stop'

try {
    $tcp = New-Object Net.Sockets.TcpClient
    $ok  = $tcp.BeginConnect($env:RM_HOST, 135, $null, $null).AsyncWaitHandle.WaitOne(4000)
    $up  = $ok -and $tcp.Connected
    $tcp.Close()
    if (-not $up) { throw 'Not reachable (RPC port 135 closed or host down)' }

    $ip   = $env:RM_HOST
    $cred = New-Object System.Management.Automation.PSCredential($env:RM_USER, (ConvertTo-SecureString $env:RM_PASS -AsPlainText -Force))
    $cim  = New-CimSession -ComputerName $ip -Credential $cred -SessionOption (New-CimSessionOption -Protocol Dcom) -OperationTimeoutSec 30
    $mapped = @()
    $unc = {
        param($path)
        $root = '\\' + $ip + '\' + $path.Substring(0, 1).ToUpper() + '$'
        if ($mapped -notcontains $root) {
            New-PSDrive -Name ('RMB' + $mapped.Count) -PSProvider FileSystem -Root $root -Credential $cred | Out-Null
            $script:mapped += $root
        }
        $root + $path.Substring(2)
    }

    # Runs one command line on the VM with an input file (rman cmdfile or sql script) written next to it;
    # {in} in the command is that file. Returns @{ lines; exit }.
    $remote = {
        param([string]$command, [string]$ext, [string]$content)
        $id  = 'drl-rman-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
        $cmd = "C:\Windows\Temp\$id.cmd"
        $in  = "C:\Windows\Temp\$id.$ext"
        $out = "C:\Windows\Temp\$id.out"
        try {
            [IO.File]::WriteAllText((& $unc $in), $content, [Text.Encoding]::ASCII)
            [IO.File]::WriteAllText((& $unc $cmd), "@echo off`r`n" + $command.Replace('{in}', $in) + "`r`necho __EXIT__%ERRORLEVEL%`r`n", [Text.Encoding]::ASCII)
            $p = Invoke-CimMethod -CimSession $cim -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = "cmd.exe /c $cmd > $out 2>&1"; CurrentDirectory = 'C:\Windows\Temp' }
            if ($p.ReturnValue -ne 0) { throw ('Could not start the command on the VM (Win32_Process.Create returned ' + $p.ReturnValue + ')') }
            for ($i = 0; $i -lt 600 -and (Get-CimInstance -CimSession $cim -ClassName Win32_Process -Filter "ProcessId=$($p.ProcessId)"); $i++) { Start-Sleep -Seconds 1 }
            $lines = @(Get-Content -LiteralPath (& $unc $out))
        }
        finally {
            foreach ($f in $cmd, $in, $out) { try { [IO.File]::Delete((& $unc $f)) } catch { } }
        }
        $exit = @($lines | Where-Object { $_ -match '^__EXIT__(-?\d+)' } | ForEach-Object { [int]($_ -replace '[^\d-]', '') })
        @{ lines = @($lines | Where-Object { $_ -notmatch '^__EXIT__' }); exit = $(if ($exit.Count) { $exit[0] } else { $null }) }
    }
    $sql = {
        param([string]$text)
        & $remote 'sqlplus -S -L "/ as sysdba" @{in}' 'sql' ("whenever sqlerror exit failure`r`nset heading off feedback off pages 0 lines 400 trimspool on`r`n" + $text + "`r`nexit`r`n")
    }
    $oraError = { param($lines) @($lines | Where-Object { $_ -match '^\s*(RMAN|ORA|SP2)-\d+' -and $_ -notmatch 'RMAN-0057[01]|RMAN-00569' } | ForEach-Object { $_.Trim() } | Select-Object -First 3) -join ' / ' }

    # Recovery area: limit, used, reclaimable (bytes) and the free space of its drive.
    $fraInfo = {
        $r = & $sql "select 'FRA|' || name || '|' || space_limit || '|' || space_used || '|' || space_reclaimable from v`$recovery_file_dest;"
        $line = @($r.lines | Where-Object { $_ -match '^FRA\|' } | Select-Object -First 1)
        if (-not $line.Count) {
            $e = & $oraError $r.lines
            return [pscustomobject]@{ error = 'Could not read the recovery area' + $(if ($e) { ': ' + $e } else { '' }) }
        }
        $f = $line[0].Trim().Split('|')
        $drive = $(if ($f[1] -match '^[A-Za-z]:') { $f[1].Substring(0, 2).ToUpper() } else { '' })
        $free = $null; $size = $null
        if ($drive) {
            $d = Get-CimInstance -CimSession $cim -ClassName Win32_LogicalDisk -Filter "DeviceID='$drive'"
            if ($d) { $free = [double]$d.FreeSpace; $size = [double]$d.Size }
        }
        [pscustomobject]@{ path = $f[1]; limit = [double]$f[2]; used = [double]$f[3]; reclaimable = [double]$f[4]; drive = $drive; driveFree = $free; driveSize = $size }
    }

    $list = {
        param($base)
        @(Get-ChildItem -LiteralPath (& $unc $base) -Force | Where-Object { $_.PSIsContainer } | Sort-Object Name | ForEach-Object {
                $files = @(Get-ChildItem -LiteralPath $_.FullName -Recurse -Force | Where-Object { -not $_.PSIsContainer })
                [pscustomobject]@{
                    name   = $_.Name
                    files  = $files.Count
                    bytes  = [double](($files | Measure-Object Length -Sum).Sum)
                    newest = $(if ($files.Count) { ($files | Sort-Object LastWriteTime | Select-Object -Last 1).LastWriteTime.ToString('yyyy-MM-dd HH:mm') } else { '' })
                }
            })
    }
    try {
        # Only the recovery area (for the table row).
        if ($env:RM_MODE -eq 'fra') {
            [pscustomobject]@{ ok = $true; fra = (& $fraInfo) } | ConvertTo-Json -Depth 4 -Compress
            return
        }

        $base = $env:RM_BACKUPSET
        if (-not $base) {
            $drives = @(Get-CimInstance -CimSession $cim -ClassName Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object { $_.DeviceID.Substring(0, 1) })
            foreach ($d in $drives) {
                $root = & $unc "${d}:\"
                $hit = @(Get-ChildItem -Path ($root + 'app\*\flash_recovery_area\*\BACKUPSET') -Force -ErrorAction SilentlyContinue | Where-Object { $_.PSIsContainer } | Select-Object -First 1)
                if ($hit.Count) { $base = "${d}:\" + $hit[0].FullName.Substring($root.Length); break }
            }
            if (-not $base) { throw 'No X:\app\*\flash_recovery_area\*\BACKUPSET folder found on the VM' }
        }
        if (-not (Test-Path -LiteralPath (& $unc $base) -PathType Container)) { throw "$base does not exist on the VM" }

        $result = [ordered]@{ ok = $true; path = $base }

        # Raise the recovery area limit.
        if ($env:RM_FRA_GB) {
            $gbWanted = [int]$env:RM_FRA_GB
            $fra = & $fraInfo
            if ($fra.error) { throw $fra.error }
            $newBytes = [double]$gbWanted * 1GB
            if ($newBytes -le $fra.limit) { throw ('The new limit (' + $gbWanted + ' GB) must be above the current one (' + ('{0:N1}' -f ($fra.limit / 1GB)) + ' GB)') }
            if ($null -ne $fra.driveFree -and $newBytes -gt $fra.used + $fra.driveFree) {
                throw ('Drive ' + $fra.drive + ' cannot hold ' + $gbWanted + ' GB: ' + ('{0:N1}' -f ($fra.used / 1GB)) + ' GB used + ' + ('{0:N1}' -f ($fra.driveFree / 1GB)) + ' GB free')
            }
            $r = & $sql "alter system set db_recovery_file_dest_size=${gbWanted}G scope=both;`r`nselect 'DONE' from dual;"
            $e = & $oraError $r.lines
            if ($r.exit -ne 0 -or $e -or -not ($r.lines -match '^\s*DONE')) { throw ('Could not change the limit' + $(if ($e) { ': ' + $e } else { ' (exit code ' + $r.exit + ')' })) }
            $result.fraChanged = 'Recovery area limit raised from ' + ('{0:N0}' -f ($fra.limit / 1GB)) + ' GB to ' + $gbWanted + ' GB'
        }

        $days   = @(& $list $base)
        $latest = @($days | Where-Object { $_.files -gt 0 } | Select-Object -Last 1 | ForEach-Object { $_.name })
        $result.latest = $(if ($latest.Count) { $latest[0] } else { '' })

        # Delete chosen day folders.
        $want = @(([string]$env:RM_DELETE).Split(',') | ForEach-Object { $_.Trim() } | Where-Object { $_ })
        if ($want.Count) {
            $deleted = @(); $failed = @(); $freed = 0
            foreach ($name in $want) {
                if ($name -notmatch '^\d{4}_\d{2}_\d{2}$') { $failed += "$name (not a day folder)"; continue }
                if ($latest -contains $name) { $failed += "$name (latest backup, kept)"; continue }
                $day = @($days | Where-Object { $_.name -eq $name })
                if (-not $day.Count) { $failed += "$name (not found)"; continue }
                $dir = Join-Path (& $unc $base) $name
                $bad = 0
                foreach ($f in @(Get-ChildItem -LiteralPath $dir -Recurse -Force | Where-Object { -not $_.PSIsContainer })) {
                    try { [IO.File]::Delete($f.FullName); $freed += $f.Length } catch { $bad++ }
                }
                if ($bad) { $failed += "$name ($bad file(s) could not be deleted)"; continue }
                try { Remove-Item -LiteralPath $dir -Recurse -Force } catch { }
                $deleted += $name
            }
            $result.deleted = $deleted
            $result.failed  = $failed
            $result.freed   = $freed

            # Make RMAN forget the pieces that are gone.
            if ($deleted.Count) {
                $r = & $remote 'rman target / cmdfile="{in}"' 'rcv' "crosscheck backup;`r`ndelete noprompt expired backup;`r`n"
                $e = & $oraError $r.lines
                $gone = @($r.lines | Where-Object { $_ -match 'Deleted (\d+) EXPIRED objects' } | ForEach-Object { [int]($_ -replace '\D', '') } | Measure-Object -Sum).Sum
                $result.rmanOk = -not ($r.exit -ne 0 -or ($r.lines -match 'ERROR MESSAGE STACK FOLLOWS'))
                $result.rman = $(if ($result.rmanOk) { 'RMAN: ' + [int]$gone + ' expired backup object(s) removed from the catalog' } else { 'RMAN crosscheck failed' + $(if ($e) { ': ' + $e } else { '' }) })
            }
            $days = @(& $list $base)
        }
        $result.days = $days
        $result.fra  = & $fraInfo
        [pscustomobject]$result | ConvertTo-Json -Depth 4 -Compress
    }
    finally {
        Remove-CimSession $cim
        for ($i = 0; $i -lt $mapped.Count; $i++) { Remove-PSDrive ('RMB' + $i) -ErrorAction SilentlyContinue }
    }
}
catch {
    [pscustomobject]@{ ok = $false; error = $_.Exception.Message } | ConvertTo-Json -Compress
}
