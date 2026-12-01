# Space on the fixed drives of one DB VM, read over WinRM; called by index.php. Prints one JSON object.
# Host and credentials come in through environment variables so the password never appears on a
# command line:
#   RM_HOST  IP of the DB VM
#   RM_USER  admin account on the VM
#   RM_PASS  its password
$ErrorActionPreference = 'Stop'

try {
    $secure = ConvertTo-SecureString $env:RM_PASS -AsPlainText -Force
    $cred   = New-Object System.Management.Automation.PSCredential($env:RM_USER, $secure)
    $opt    = New-PSSessionOption -OpenTimeout 10000 -OperationTimeout 30000

    # Plain strings back from the VM (Get-WmiObject also works on old PowerShell 2 servers).
    $lines = @(Invoke-Command -ComputerName $env:RM_HOST -Credential $cred -Authentication Negotiate -SessionOption $opt -ScriptBlock {
            $name = $env:COMPUTERNAME
            Get-WmiObject Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object {
                $name + '|' + $_.DeviceID + '|' + $_.Size + '|' + $_.FreeSpace
            }
        })

    $hostName = $null
    $disks = @(foreach ($line in $lines) {
            $p = ([string]$line).Split('|')
            $hostName = $p[0]
            [pscustomobject]@{ drive = $p[1]; size = [double]$p[2]; free = [double]$p[3] }
        })

    [pscustomobject]@{ ok = $true; host = $hostName; disks = $disks; checked = (Get-Date).ToString('HH:mm:ss') } | ConvertTo-Json -Depth 4 -Compress
}
catch {
    [pscustomobject]@{ ok = $false; error = $_.Exception.Message } | ConvertTo-Json -Compress
}
