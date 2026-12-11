<#
Signs and publishes a Kanon Connector release that GitHub Actions has built as a draft.
Run it on your own computer, in your own PowerShell window, from a checkout of the repository:

    .\bin\publish-release.ps1 v1.3.0

Before it asks for anything it checks that:
  - the tagged commit is on main
  - the draft was made by GitHub Actions and holds only kanon-connector.zip
  - every file in the zip is byte for byte the file in the tagged commit, with nothing added or missing
  - the zip's version matches the tag
Then it shows the commit and asks you to type "publish", then asks for the signing key (paste it
from your password manager; it is not shown, saved or sent anywhere). It signs the zip on this
computer, in a container with no network, checks both signatures against the public key built into
the zip, uploads them and publishes the release.

Two signatures go up with every release:
  kanon-connector.zip.sig     over the zip alone, which stores on 1.2.1 and older check
  kanon-connector.zip.v2.sig  over the slug, the version and the zip's SHA-256, which newer stores check

Needs: Git, GitHub CLI (gh, signed in) and Docker Desktop.
Read any change to this file or to bin/sign.php before you run it: they are what sees the key.
#>
param([Parameter(Mandatory = $true)][string]$Tag)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2

$Repo = 'Kanon-Logistics/kanon-connector'
$RepoUrl = "https://github.com/$Repo.git"
$Slug = 'kanon-connector'
$Zip = 'kanon-connector.zip'
# php:8.3-cli, pinned so the image that sees the key cannot change underneath you.
$PhpImage = 'php:8.3-cli@sha256:a59cecda6bd7ba9b117d3f1047963fdd6e04f8a87012401831ef3caf44324f9a'

if ($Tag -notmatch '^v(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)$') { throw "The tag must look like v1.3.0 or v1.3.0-beta.1." }
$Version = $Matches[1]
$IsPrerelease = $Version.Contains('-')

function Assert-Exit([string]$What) {
    if ($LASTEXITCODE -ne 0) { throw "$What failed (exit code $LASTEXITCODE). Nothing was published." }
}

function Get-GitBlobId([byte[]]$Bytes) {
    $header = [Text.Encoding]::ASCII.GetBytes("blob $($Bytes.Length)`0")
    $all = New-Object byte[] ($header.Length + $Bytes.Length)
    [Array]::Copy($header, 0, $all, 0, $header.Length)
    [Array]::Copy($Bytes, 0, $all, $header.Length, $Bytes.Length)
    $sha1 = [Security.Cryptography.SHA1]::Create()
    try { return (($sha1.ComputeHash($all) | ForEach-Object { $_.ToString('x2') }) -join '') } finally { $sha1.Dispose() }
}

# The same rule as the build step in release.yml: leave out any path part that starts with .git or is named bin.
function Test-Shipped([string]$Path) {
    foreach ($part in $Path.Split('/')) { if ($part.StartsWith('.git') -or $part -eq 'bin') { return $false } }
    return $true
}

$RepoDir = Split-Path -Parent $PSScriptRoot
$outputEncoding = [Console]::OutputEncoding
[Console]::OutputEncoding = New-Object Text.UTF8Encoding $false
$dir = Join-Path ([IO.Path]::GetTempPath()) ("kanon-release-" + [guid]::NewGuid().ToString('N'))
$refMain = 'refs/kanon-publish/main'
$refTag = 'refs/kanon-publish/tag'
try {
    docker version --format '{{.Server.Version}}' | Out-Null
    Assert-Exit 'Docker (is Docker Desktop running?)'

    # 1. The tagged commit, fetched straight from GitHub, must be on main.
    git -C $RepoDir fetch --no-tags --quiet $RepoUrl "+refs/heads/main:$refMain" "+refs/tags/${Tag}:$refTag"
    Assert-Exit "Fetching main and $Tag from GitHub"
    $commit = (git -C $RepoDir rev-parse "${refTag}^{commit}").Trim()
    Assert-Exit 'Reading the tagged commit'
    git -C $RepoDir merge-base --is-ancestor $commit $refMain
    if ($LASTEXITCODE -ne 0) { throw "$Tag ($commit) is not on main. Not signing it." }
    $subject = (git -C $RepoDir log -1 --format='%h  %s  (%an, %ad)' --date=short $commit).Trim()

    # 2. The draft: made by GitHub Actions for this tag, holding only the zip.
    $release = gh release view $Tag -R $Repo --json isDraft,isPrerelease,author,assets,tagName | ConvertFrom-Json
    Assert-Exit "Reading the $Tag release"
    if ($release.tagName -ne $Tag) { throw "GitHub returned release $($release.tagName), not $Tag." }
    if (-not $release.isDraft) { throw "$Tag is already published." }
    if ($release.author.login -ne 'github-actions[bot]') { throw "$Tag was not made by GitHub Actions (author: $($release.author.login)). Not signing it." }
    if ([bool]$release.isPrerelease -ne $IsPrerelease) { throw "$Tag should be a $(if ($IsPrerelease) { 'pre-release' } else { 'normal release' }), but the draft is not." }
    $names = @($release.assets | ForEach-Object { $_.name })
    if ($names.Count -ne 1 -or $names[0] -ne $Zip) { throw "The draft should hold only $Zip. It holds: $($names -join ', ')" }

    New-Item -ItemType Directory -Path $dir | Out-Null
    gh release download $Tag -R $Repo -p $Zip -D $dir
    Assert-Exit "Downloading $Zip"
    $zipPath = Join-Path $dir $Zip
    $sha = (Get-FileHash $zipPath -Algorithm SHA256).Hash.ToLower()

    # 3. Every file in the zip must be the file in the tagged commit, and nothing else.
    $expected = @{}
    $tree = (git -C $RepoDir ls-tree -r -z --full-tree $commit | Out-String)
    Assert-Exit 'Listing the tagged commit'
    foreach ($record in $tree.Split([char]0)) {
        if ($record.Trim() -eq '') { continue }
        $tab = $record.IndexOf("`t")
        $meta = $record.Substring(0, $tab).Trim().Split(' ')
        $path = $record.Substring($tab + 1)
        if (-not (Test-Shipped $path)) { continue }
        if ($meta[0] -ne '100644' -and $meta[0] -ne '100755') { throw "$path in the tagged commit is not a plain file (mode $($meta[0]))." }
        $expected["$Slug/$path"] = $meta[2]
    }
    if ($expected.Count -eq 0) { throw 'The tagged commit has no files to ship.' }

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $seen = @{}
    $main = $null
    $archive = [IO.Compression.ZipFile]::OpenRead($zipPath)
    try {
        foreach ($entry in $archive.Entries) {
            $name = $entry.FullName
            if ($name.EndsWith('/')) {
                if ($entry.Length -ne 0 -or -not $name.StartsWith("$Slug/")) { throw "Unexpected folder entry in the zip: $name" }
                continue
            }
            if ($seen.ContainsKey($name)) { throw "The zip holds $name twice." }
            if (-not $expected.ContainsKey($name)) { throw "The zip holds $name, which is not in the tagged commit." }
            $stream = $entry.Open()
            $buffer = New-Object IO.MemoryStream
            try { $stream.CopyTo($buffer) } finally { $stream.Dispose() }
            $bytes = $buffer.ToArray()
            if ((Get-GitBlobId $bytes) -ne $expected[$name]) { throw "$name in the zip differs from the tagged commit." }
            $seen[$name] = $true
            if ($name -eq "$Slug/$Slug.php") { $main = (New-Object Text.UTF8Encoding $false).GetString($bytes) }
        }
    } finally { $archive.Dispose() }
    $missing = @($expected.Keys | Where-Object { -not $seen.ContainsKey($_) })
    if ($missing.Count -gt 0) { throw "The zip is missing: $($missing -join ', ')" }
    if ($null -eq $main) { throw "The zip has no $Slug/$Slug.php." }

    $header = [regex]::Match($main, '(?m)^\s*\*\s*Version:\s*(\S+)').Groups[1].Value
    $constant = [regex]::Match($main, "define\( 'KANON_CONNECTOR_VERSION', '([^']+)' \)").Groups[1].Value
    $publicKey = [regex]::Match($main, "define\( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY', '([^']+)' \)").Groups[1].Value
    if ($header -ne $Version -or $constant -ne $Version) { throw "The zip says version $header / $constant, not $Version." }
    if (-not $publicKey) { throw "The zip has no KANON_CONNECTOR_UPDATE_PUBLIC_KEY, so stores could not verify it." }

    Write-Host ""
    Write-Host "Release   $Tag (draft made by GitHub Actions$(if ($IsPrerelease) { ', pre-release: beta-channel stores only' }))"
    Write-Host "Commit    $subject"
    Write-Host "          $commit, on main"
    Write-Host "Zip       $($seen.Count) files, each identical to that commit"
    Write-Host "SHA-256   $sha"
    Write-Host "Key       $publicKey (public key in this release)"
    Write-Host ""
    if ((Read-Host 'Type publish to sign and publish this release') -ne 'publish') { Write-Host 'Stopped. Nothing was signed.'; return }

    # 4. Sign in a container with no network, the zip and bin/ mounted read-only.
    $secure = Read-Host 'Paste the Kanon Connector signing key' -AsSecureString
    $env:KANON_SIGNING_KEY = [Net.NetworkCredential]::new('', $secure).Password
    $secure.Dispose()
    $bin = $PSScriptRoot
    $signed = @(docker run --rm --network none -e KANON_SIGNING_KEY -v "${dir}:/r:ro" -v "${bin}:/kanon-bin:ro" $PhpImage php /kanon-bin/sign.php "/r/$Zip" $Version)
    $signExit = $LASTEXITCODE
    Remove-Item Env:KANON_SIGNING_KEY -ErrorAction SilentlyContinue
    if ($signExit -ne 0) { throw 'Signing failed. Nothing was published.' }
    $lines = @($signed | ForEach-Object { "$_".Trim() } | Where-Object { $_ })
    if ($lines.Count -ne 2) { throw 'Signing did not return two signatures. Nothing was published.' }
    $legacySig = $lines[0]
    $v2Sig = $lines[1]

    # 5. Both signatures must check out against the public key built into the zip.
    docker run --rm --network none -v "${dir}:/r:ro" -v "${bin}:/kanon-bin:ro" $PhpImage php /kanon-bin/verify.php "/r/$Zip" $Version $publicKey $legacySig $v2Sig
    if ($LASTEXITCODE -ne 0) { throw 'That key does not match the public key built into this release. Nothing was published.' }

    # 6. Make sure the draft still holds the zip that was signed, then upload and publish.
    $recheck = Join-Path $dir 'recheck'
    New-Item -ItemType Directory -Path $recheck | Out-Null
    gh release download $Tag -R $Repo -p $Zip -D $recheck
    Assert-Exit "Downloading $Zip again"
    if ((Get-FileHash (Join-Path $recheck $Zip) -Algorithm SHA256).Hash.ToLower() -ne $sha) { throw "$Zip on the draft changed while signing. Nothing was published." }

    $legacyPath = Join-Path $dir "$Zip.sig"
    $v2Path = Join-Path $dir "$Zip.v2.sig"
    [IO.File]::WriteAllText($legacyPath, $legacySig + "`n")
    [IO.File]::WriteAllText($v2Path, $v2Sig + "`n")
    gh release upload $Tag $legacyPath $v2Path -R $Repo
    Assert-Exit 'Uploading the signatures'
    if ($IsPrerelease) {
        gh release edit $Tag -R $Repo --draft=false --prerelease --latest=false | Out-Null
    } else {
        gh release edit $Tag -R $Repo --draft=false --latest | Out-Null
    }
    Assert-Exit 'Publishing the release'
    Write-Host "Published $Tag. Stores find it on WordPress's next update check (within 12 hours)."
} finally {
    Remove-Item Env:KANON_SIGNING_KEY -ErrorAction SilentlyContinue
    Remove-Item -Recurse -Force $dir -ErrorAction SilentlyContinue
    git -C $RepoDir update-ref -d $refMain 2>$null
    git -C $RepoDir update-ref -d $refTag 2>$null
    [Console]::OutputEncoding = $outputEncoding
}
