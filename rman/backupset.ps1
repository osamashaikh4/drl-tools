# Lists, and on request deletes, the day folders of a DB VM's RMAN backup sets
# (X:\app\<user>\flash_recovery_area\<DB>\BACKUPSET\YYYY_MM_DD); called by index.php. Prints one JSON object.
# Files are read and deleted over the admin share. After a delete, rman "crosscheck backup" and
# "delete noprompt expired backup" run on the VM (WMI over DCOM) so the control file forgets the deleted pieces.
# The newest day folder that holds backup pieces is never deleted: it is the latest backup.
#   RM_HOST, RM_USER, RM_PASS  VM and admin account (through the environment, never on a command line)
#   RM_BACKUPSET               BACKUPSET folder already saved for the VM ('' = find it)
#   RM_DELETE                  day folders to delete, comma separated ('' = only list)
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

        $days   = & $list $base
        $latest = @($days | Where-Object { $_.files -gt 0 } | Select-Object -Last 1 | ForEach-Object { $_.name })
        $result = [ordered]@{ ok = $true; path = $base; latest = $(if ($latest.Count) { $latest[0] } else { '' }) }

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
                $id  = 'drl-rman-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
                $cmd = "C:\Windows\Temp\$id.cmd"
                $rcv = "C:\Windows\Temp\$id.rcv"
                $out = "C:\Windows\Temp\$id.out"
                try {
                    [IO.File]::WriteAllText((& $unc $rcv), "crosscheck backup;`r`ndelete noprompt expired backup;`r`n", [Text.Encoding]::ASCII)
                    [IO.File]::WriteAllText((& $unc $cmd), "@echo off`r`nrman target / cmdfile=`"$rcv`"`r`necho __EXIT__%ERRORLEVEL%`r`n", [Text.Encoding]::ASCII)
                    $p = Invoke-CimMethod -CimSession $cim -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = "cmd.exe /c $cmd > $out 2>&1"; CurrentDirectory = 'C:\Windows\Temp' }
                    if ($p.ReturnValue -ne 0) { throw ('Could not start rman (Win32_Process.Create returned ' + $p.ReturnValue + ')') }
                    for ($i = 0; $i -lt 600 -and (Get-CimInstance -CimSession $cim -ClassName Win32_Process -Filter "ProcessId=$($p.ProcessId)"); $i++) { Start-Sleep -Seconds 1 }
                    $lines = @(Get-Content -LiteralPath (& $unc $out))
                }
                finally {
                    foreach ($f in $cmd, $rcv, $out) { try { [IO.File]::Delete((& $unc $f)) } catch { } }
                }
                $exit = @($lines | Where-Object { $_ -match '^__EXIT__(-?\d+)' } | ForEach-Object { [int]($_ -replace '\D', '') })
                $errs = @($lines | Where-Object { $_ -match '^\s*(RMAN|ORA)-\d+' -and $_ -notmatch 'RMAN-0057[01]|RMAN-00569' } | ForEach-Object { $_.Trim() } | Select-Object -First 3)
                $gone = @($lines | Where-Object { $_ -match 'Deleted (\d+) EXPIRED objects' } | ForEach-Object { [int]($_ -replace '\D', '') } | Measure-Object -Sum).Sum
                $result.rman = $(if (($exit.Count -and $exit[0] -ne 0) -or ($lines -match 'ERROR MESSAGE STACK FOLLOWS')) {
                        'RMAN crosscheck failed' + $(if ($errs.Count) { ': ' + ($errs -join ' / ') } else { '' })
                    } else { 'RMAN: ' + [int]$gone + ' expired backup object(s) removed from the catalog' })
                $result.rmanOk = $result.rman -notmatch 'failed'
            }
            $days = & $list $base
        }
        $result.days = $days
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
