# Space on the fixed drives of one DB VM (WMI over DCOM) and the subfolders of its E:\DBB (over the
# admin share, for choosing the branch folder); called by index.php. Prints one JSON object.
# Values come in through environment variables so the password never appears on a command line:
#   RM_HOST  IP of the DB VM
#   RM_USER  admin account on the VM
#   RM_PASS  its password
#   RM_DDB   E:\DBB
$ErrorActionPreference = 'Stop'

try {
    # A VM that is off or unreachable would make DCOM wait for a long time; check the RPC port first.
    $tcp = New-Object Net.Sockets.TcpClient
    $ok  = $tcp.BeginConnect($env:RM_HOST, 135, $null, $null).AsyncWaitHandle.WaitOne(4000)
    $up  = $ok -and $tcp.Connected
    $tcp.Close()
    if (-not $up) { throw 'Not reachable (RPC port 135 closed or host down)' }

    $secure = ConvertTo-SecureString $env:RM_PASS -AsPlainText -Force
    $cred   = New-Object System.Management.Automation.PSCredential($env:RM_USER, $secure)
    $cim    = New-CimSession -ComputerName $env:RM_HOST -Credential $cred -SessionOption (New-CimSessionOption -Protocol Dcom) -OperationTimeoutSec 30
    try {
        $os    = Get-CimInstance -CimSession $cim -ClassName Win32_OperatingSystem
        $disks = @(Get-CimInstance -CimSession $cim -ClassName Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object {
                [pscustomobject]@{ drive = $_.DeviceID; size = [double]$_.Size; free = [double]$_.FreeSpace }
            })
    }
    finally { Remove-CimSession $cim }

    $folders = @()
    $folderError = $null
    if ($env:RM_DDB) { try {
        $ddb   = $env:RM_DDB
        $share = '\\' + $env:RM_HOST + '\' + $ddb.Substring(0, 1) + '$'
        New-PSDrive -Name RMDDB -PSProvider FileSystem -Root $share -Credential $cred | Out-Null
        $folders = @(Get-ChildItem -LiteralPath ($share + $ddb.Substring(2)) -Force | Where-Object { $_.PSIsContainer } | ForEach-Object { $_.Name } | Sort-Object)
        Remove-PSDrive RMDDB
    }
    catch { $folderError = $_.Exception.Message } }

    [pscustomobject]@{
        ok = $true; host = $os.CSName; disks = $disks; folders = $folders; folderError = $folderError
        checked = (Get-Date).ToString('HH:mm:ss')
    } | ConvertTo-Json -Depth 4 -Compress
}
catch {
    [pscustomobject]@{ ok = $false; error = $_.Exception.Message } | ConvertTo-Json -Compress
}
