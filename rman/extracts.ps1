# GoldenGate processes of one DB VM ("info all" from ggsci), for choosing on the page which extracts must
# be running; called by index.php. Prints one JSON object. ggsci is started with WMI over DCOM and its
# output is read back over the admin share.
#   RM_HOST, RM_USER, RM_PASS  VM and admin account (through the environment, never on a command line)
#   RM_GGSCI                   folder of ggsci.exe on the VM (E:\goldengate)
$ErrorActionPreference = 'Stop'

try {
    $tcp = New-Object Net.Sockets.TcpClient
    $ok  = $tcp.BeginConnect($env:RM_HOST, 135, $null, $null).AsyncWaitHandle.WaitOne(4000)
    $up  = $ok -and $tcp.Connected
    $tcp.Close()
    if (-not $up) { throw 'Not reachable (RPC port 135 closed or host down)' }

    $cred  = New-Object System.Management.Automation.PSCredential($env:RM_USER, (ConvertTo-SecureString $env:RM_PASS -AsPlainText -Force))
    $dir   = $env:RM_GGSCI.TrimEnd('\')
    $share = '\\' + $env:RM_HOST + '\C$'
    New-PSDrive -Name RMGG -PSProvider FileSystem -Root $share -Credential $cred | Out-Null
    $id  = 'drl-rman-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
    $cmd = "C:\Windows\Temp\$id.cmd"
    $out = "C:\Windows\Temp\$id.out"
    $cim = New-CimSession -ComputerName $env:RM_HOST -Credential $cred -SessionOption (New-CimSessionOption -Protocol Dcom) -OperationTimeoutSec 30
    try {
        [IO.File]::WriteAllText($share + $cmd.Substring(2), "@echo off`r`ncd /d `"$dir`"`r`nif not exist ggsci.exe echo __NOGGSCI__`r`necho info all | ggsci.exe`r`n", [Text.Encoding]::ASCII)
        $p = Invoke-CimMethod -CimSession $cim -ClassName Win32_Process -MethodName Create -Arguments @{ CommandLine = "cmd.exe /c $cmd > $out 2>&1"; CurrentDirectory = 'C:\Windows\Temp' }
        if ($p.ReturnValue -ne 0) { throw ('Could not start ggsci (Win32_Process.Create returned ' + $p.ReturnValue + ')') }
        for ($i = 0; $i -lt 60 -and (Get-CimInstance -CimSession $cim -ClassName Win32_Process -Filter "ProcessId=$($p.ProcessId)"); $i++) { Start-Sleep -Milliseconds 500 }
        $lines = @(Get-Content -LiteralPath ($share + $out.Substring(2)))
    }
    finally {
        foreach ($f in $cmd, $out) { try { [IO.File]::Delete($share + $f.Substring(2)) } catch { } }
        Remove-CimSession $cim
        Remove-PSDrive RMGG
    }
    if ($lines -contains '__NOGGSCI__') { throw "$dir\ggsci.exe not found" }

    $manager  = $null
    $extracts = @()
    foreach ($line in $lines) {
        if ($line -match '\b(MANAGER|EXTRACT)\s+(RUNNING|STOPPED|ABENDED|STARTING|STOPPING)\b\s*(\S*)\s*(\S*)\s*(\S*)') {
            if ($Matches[1] -eq 'MANAGER') { $manager = $Matches[2] }
            else { $extracts += [pscustomobject]@{ name = $Matches[3]; status = $Matches[2]; sinceCheckpoint = $Matches[5] } }
        }
    }
    if (-not $manager) { throw ('No MANAGER line in the info all output: ' + (($lines | Where-Object { $_.Trim() }) -join ' / ')) }

    [pscustomobject]@{ ok = $true; manager = $manager; extracts = $extracts } | ConvertTo-Json -Depth 4 -Compress
}
catch {
    [pscustomobject]@{ ok = $false; error = $_.Exception.Message } | ConvertTo-Json -Compress
}
