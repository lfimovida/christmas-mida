$ErrorActionPreference='Stop'
$secretFile='C:\Users\franc\.mida-meet-pilot\secrets.clixml'
$encrypted=Import-Clixml -LiteralPath $secretFile
if (!$encrypted.ContainsKey('MIDA_PILOT_AUTHORITY_KEY')) {
    $bytes=New-Object byte[] 32
    $rng=[Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $encrypted['MIDA_PILOT_AUTHORITY_KEY']=ConvertTo-SecureString ([Convert]::ToBase64String($bytes)) -AsPlainText -Force
    $temporary="$secretFile.authority-new"
    $encrypted | Export-Clixml -LiteralPath $temporary
    Set-Acl -LiteralPath $temporary -AclObject (Get-Acl -LiteralPath $secretFile)
    Move-Item -LiteralPath $temporary -Destination $secretFile -Force
}
$repo=Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../../..')
$control=Join-Path $repo '.local-validation/pilot-control'
New-Item -Path $control -ItemType Directory -Force | Out-Null
$operatorSid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
& icacls.exe $control /inheritance:r /grant:r "*${operatorSid}:(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Pilot control ACL failed' }
Write-Output 'CONFIGURED: independent DPAPI authority key and operator-only control directory. No authority decision issued.'
