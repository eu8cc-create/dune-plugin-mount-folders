# Builds dune_plugin_mount_folders.zip from the mount_folders folder.
# Run: powershell -ExecutionPolicy Bypass -File build.ps1
#
# Important: ZIP entry names must use forward slashes ("bin/mount_folders.sh"),
# otherwise the Dune installer may not create the bin/ directory.

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $MyInvocation.MyCommand.Path
$src  = (Join-Path $root 'mount_folders').TrimEnd('\', '/')
$out  = Join-Path $root 'dune_plugin_mount_folders.zip'

if (-not (Test-Path $src)) {
    throw "Source folder not found: $src"
}

if (Test-Path $out) {
    Remove-Item $out -Force
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$zip = [System.IO.Compression.ZipFile]::Open($out, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    Get-ChildItem -Path $src -Recurse -File | ForEach-Object {
        $relative = $_.FullName.Substring($src.Length + 1).Replace('\', '/')
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
            $zip,
            $_.FullName,
            $relative,
            [System.IO.Compression.CompressionLevel]::Optimal
        )
    }
}
finally {
    $zip.Dispose()
}

Write-Host "Built: $out"
