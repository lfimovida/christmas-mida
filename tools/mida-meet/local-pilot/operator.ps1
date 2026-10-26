param([ValidateSet('prepare','retry-prepare','status','approve-join','launch','attest','start','stop','revoke','media')][string]$Action='status')
$ErrorActionPreference='Stop'
$repo=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../../..')).Path
$encrypted=Import-Clixml -LiteralPath 'C:\Users\franc\.mida-meet-pilot\secrets.clixml'
$names=@('MIDA_PILOT_DB_PASSWORD','MIDA_PILOT_APP_KEY','MIDA_MEET_WORKER_TOKEN','WEBHOOK_SECRET','MIDA_PILOT_AUTHORITY_KEY')
try {
    foreach($name in $names){
        $credential=[Management.Automation.PSCredential]::new('pilot',$encrypted[$name])
        [Environment]::SetEnvironmentVariable($name,$credential.GetNetworkCredential().Password,'Process')
    }
    $env:MIDA_PILOT_OPERATOR_SID=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $env:MIDA_PILOT_DB_CONNECTION='mysql';$env:MIDA_PILOT_DB_HOST='127.0.0.1';$env:MIDA_PILOT_DB_PORT='3310'
    $env:MIDA_PILOT_DB_DATABASE='mida_meet_pilot_local';$env:MIDA_PILOT_DB_USERNAME='mida_meet_pilot'
    $env:PHP_INI_SCAN_DIR=Join-Path $repo '.local-validation/php-ini'
    $runtime=Get-Content -LiteralPath (Join-Path $repo '.local-validation/pilot-ingress/runtime.json') -Raw | ConvertFrom-Json
    if($runtime.active -eq $true){
        $state=Get-Content -LiteralPath (Join-Path $repo '.local-validation/pilot-ingress/active.json') -Raw | ConvertFrom-Json
        $controller=Get-CimInstance Win32_Process -Filter "ProcessId=$($state.controllerPid)"
        if(!$controller -or $controller.CommandLine -notlike '*lf-meetings-ready-20oct*pilot-ingress.mjs*' -or $runtime.PUBLIC_URL -cne "https://$($state.host)") { throw 'Inactive pilot controller' }
        foreach($name in @('PUBLIC_URL','MIDA_MEET_CALLBACK_ORIGIN','MIDA_MEET_CALLBACK_ORIGINS')){[Environment]::SetEnvironmentVariable($name,$runtime.$name,'Process')}
    }
    $node='C:\Users\franc\.cache\codex-runtimes\codex-primary-runtime\dependencies\node\bin\node.exe'
    $script=Join-Path $repo 'tools/mida-meet/scripts/pilot-operator.mjs'
    if($Action -in 'prepare','approve-join','attest'){
        Write-Host 'Introduzir JSON privado (nao e mostrado nem guardado no historico):'
        $private=Read-Host -AsSecureString
        $inputCredential=[Management.Automation.PSCredential]::new('input',$private)
        $inputCredential.GetNetworkCredential().Password | & $node $script $Action
    }else{& $node $script $Action}
    exit $LASTEXITCODE
}finally{foreach($name in $names){[Environment]::SetEnvironmentVariable($name,$null,'Process')}}
