# Finds a DB VM's RMan setup and its GoldenGate processes; called by index.php. Read-only on the VM.
# Prints one JSON object:
#   ggsci     folder of the running GoldenGate (where mgr.exe runs from; else the first X:\*\ggsci.exe)
#   dbb       X:\DBB on the first fixed drive that has one, or '' when there is none
#   log       its log folder (log / Log / Logs), folders = its other subfolders, folder = the only one of them
#   manager, extracts[]   from "ggsci info all"
# ggsci is started with WMI over DCOM and its output read back over the admin share.
#   RM_HOST, RM_USER, RM_PASS  VM and admin account (through the environment, never on a command line)
#   RM_GGSCI                   GoldenGate folder already chosen for the VM ('' = find it)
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
            New-PSDrive -Name ('RMD' + $mapped.Count) -PSProvider FileSystem -Root $root -Credential $cred | Out-Null
            $script:mapped += $root
        }
        $root + $path.Substring(2)
    }
    try {
        $drives = @(Get-CimInstance -CimSession $cim -ClassName Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object { $_.DeviceID.Substring(0, 1) })

        # GoldenGate: the folder the manager runs from, else the first top-level folder holding ggsci.exe.
        $gg = $env:RM_GGSCI
        if (-not $gg) {
            $mgr = @(Get-CimInstance -CimSession $cim -ClassName Win32_Process -Filter "Name='mgr.exe'" | Where-Object { $_.ExecutablePath })
            if ($mgr.Count) { $gg = Split-Path $mgr[0].ExecutablePath }
        }
        if (-not $gg) {
            foreach ($d in $drives) {
                $hit = @(Get-ChildItem -LiteralPath (& $unc "${d}:\") -Directory -Force -ErrorAction SilentlyContinue | Where-Object { Test-Path -LiteralPath (Join-Path $_.FullName 'ggsci.exe') } | Select-Object -First 1)
                if ($hit.Count) { $gg = "${d}:\" + $hit[0].Name; break }
            }
        }

        # DBB: first drive with X:\DBB (one that has a log folder wins).
        $dbb = ''; $log = ''; $folders = @()
        foreach ($d in $drives) {
            $p = & $unc "${d}:\DBB"
            if (-not (Test-Path -LiteralPath $p -PathType Container)) { continue }
            $subs = @(Get-ChildItem -LiteralPath $p -Directory -Force | ForEach-Object { $_.Name } | Sort-Object)
            $l = @($subs | Where-Object { $_ -match '^logs?$' } | Select-Object -First 1)
            if (-not $dbb -or $l.Count) {
                $dbb = "${d}:\DBB"; $log = if ($l.Count) { $l[0] } else { '' }; $folders = @($subs | Where-Object { $_ -notmatch '^logs?$' })
            }
            if ($l.Count) { break }
        }

        # GoldenGate processes
        $manager = $null; $extracts = @(); $ggError = $null
        if (-not $gg) { $ggError = 'GoldenGate (ggsci.exe) not found on the VM' }
        else {
            $id  = 'drl-rman-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
            $cmd = "C:\Windows\Temp\$id.cmd"
            $out = "C:\Windows\Temp\$id.out"
            try {
                [IO.File]::WriteAllText((& $unc $cmd), "@echo off`r`ncd /d `"$gg`"`r`nif not exist ggsci.exe echo __NOGGSCI__`r`necho info all | ggsci.exe`r`n", [Text.Encoding]::ASCII)
                $p = Invoke-CimMethod -CimSession $cim -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = "cmd.exe /c $cmd > $out 2>&1"; CurrentDirectory = 'C:\Windows\Temp' }
                if ($p.ReturnValue -ne 0) { throw ('Could not start ggsci (Win32_Process.Create returned ' + $p.ReturnValue + ')') }
                for ($i = 0; $i -lt 60 -and (Get-CimInstance -CimSession $cim -ClassName Win32_Process -Filter "ProcessId=$($p.ProcessId)"); $i++) { Start-Sleep -Milliseconds 500 }
                $lines = @(Get-Content -LiteralPath (& $unc $out))
            }
            finally {
                foreach ($f in $cmd, $out) { try { [IO.File]::Delete((& $unc $f)) } catch { } }
            }
            if ($lines -contains '__NOGGSCI__') { $ggError = "$gg\ggsci.exe not found" }
            foreach ($line in $lines) {
                if ($line -match '\b(MANAGER|EXTRACT)\s+(RUNNING|STOPPED|ABENDED|STARTING|STOPPING)\b\s*(\S*)\s*(\S*)\s*(\S*)') {
                    if ($Matches[1] -eq 'MANAGER') { $manager = $Matches[2] }
                    else { $extracts += [pscustomobject]@{ name = $Matches[3]; status = $Matches[2]; sinceCheckpoint = $Matches[5] } }
                }
            }
            if (-not $ggError -and -not $manager) { $ggError = 'No MANAGER line in the info all output' }
        }
    }
    finally {
        Remove-CimSession $cim
        for ($i = 0; $i -lt $mapped.Count; $i++) { Remove-PSDrive ('RMD' + $i) -ErrorAction SilentlyContinue }
    }

    [pscustomobject]@{
        ok = $true; ggsci = $gg; dbb = $dbb; log = $log; folders = $folders
        folder = $(if ($folders.Count -eq 1) { $folders[0] } else { '' })
        manager = $manager; extracts = $extracts; ggError = $ggError
    } | ConvertTo-Json -Depth 4 -Compress
}
catch {
    [pscustomobject]@{ ok = $false; error = $_.Exception.Message } | ConvertTo-Json -Compress
}
