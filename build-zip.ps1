# Builds a WordPress-compatible plugin ZIP (forward-slash paths for Linux hosts).
$ErrorActionPreference = 'Stop'

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$slug = 'voodoo-token-payment-gateway'
$destination = Join-Path (Split-Path -Parent $here) ($slug + '.zip')

if (Test-Path $destination) {
    Remove-Item $destination -Force
}

$zip = [System.IO.Compression.ZipFile]::Open($destination, 'Create')
Get-ChildItem -Path $here -Recurse -File | ForEach-Object {
    $relative = $_.FullName.Substring($here.Length).TrimStart('\')
    $entryName = $slug + '/' + ($relative -replace '\\', '/')
    [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $_.FullName, $entryName) | Out-Null
}
$zip.Dispose()

Write-Host "Created $destination"