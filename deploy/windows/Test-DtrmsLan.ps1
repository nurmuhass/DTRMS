param(
    [string]$Url = 'https://127.0.0.1:8443/login',
    [string]$CertificatePath
)

$ErrorActionPreference = 'Stop'
$target = [uri]$Url
if ($target.Scheme -ne 'https' -or $target.Host -notin @('127.0.0.1','localhost','10.0.50.178') -or $target.Port -ne 8443) {
    throw 'Use the local DTRMS HTTPS listener on port 8443.'
}

netstat -ano | Select-String ':(80|443|8443|9078|3306|33742|33795)\s+.*LISTENING'
$options = @('--noproxy','*','--silent','--show-error','--max-time','8',
    '--output','NUL','--write-out','HTTP %{http_code}\n','--fail')
if ($CertificatePath) {
    $options += @('--cacert',(Resolve-Path -LiteralPath $CertificatePath).Path)
}
& curl.exe @options $target.AbsoluteUri
exit $LASTEXITCODE
