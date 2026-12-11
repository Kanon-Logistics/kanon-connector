<#
Signs and publishes a Kanon Connector release that GitHub Actions has built as a draft.
Run it on your own computer, in your own PowerShell window, after you have pushed the tag:

    .\bin\publish-release.ps1 v1.3.0

Before it asks for anything it checks that:
  - the tag on GitHub points at the same commit as your own local tag, and that commit is on main
  - the draft was made by GitHub Actions and holds only kanon-connector.zip
  - every file in the zip is byte for byte the file in that commit, with nothing added or missing
  - the zip's version matches the tag
It shows the commits since the previous release and asks you to type "publish". Then it asks for
the signing key (paste it from your password manager; it is not shown or saved). It signs on this
computer, in a container with no network, passing the key on standard input. It checks the
signatures, uploads them and publishes the release.

Signatures that go up with a release:
  kanon-connector.zip.v2.sig  over the slug, the version and the zip's SHA-256. Every store from
                              the next version on checks this one.
  kanon-connector.zip.sig     over the zip alone, for stores still on 1.2.1 or older. Stable
                              releases only. Pass -NoLegacySignature once no store runs 1.2.1.

If the public key in the release differs from the one 1.2.1 stores trust (a key rotation), it asks
for both keys: the new one signs the .v2.sig, the old one the .sig.

Needs: Git, GitHub CLI (gh, signed in) and Docker Desktop.
This script, bin/sign.php and bin/verify.php are what see the key. Run it from a checkout that only
you work in, and read any change to bin/ before you run it.
#>
param(
    [Parameter(Mandatory = $true)][string]$Tag,
    [switch]$NoLegacySignature
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2

$Repo = 'Kanon-Logistics/kanon-connector'
$RepoUrl = "https://github.com/$Repo.git"
$Slug = 'kanon-connector'
$Zip = 'kanon-connector.zip'
# The public key built into 1.2.1 and every earlier release: what those stores check the .sig against.
$LegacyPublicKey = 'ewDXIVtGoeKs8x2uC+mtHglXvilpls4T3ZGwTgbSxTw='
# php:8.3-cli, pinned so the image that sees the key cannot change underneath you.
$PhpImage = 'php:8.3-cli@sha256:a59cecda6bd7ba9b117d3f1047963fdd6e04f8a87012401831ef3caf44324f9a'

if ($Tag -cnotmatch '^v([0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]+)?)$') { throw "The tag must look like v1.3.0 or v1.3.0-beta.1." }
$Version = $Matches[1]
$IsPrerelease = $Version.Contains('-')
$WithLegacy = -not $IsPrerelease -and -not $NoLegacySignature

function Assert-Exit([string]$What) {
    if ($LASTEXITCODE -ne 0) { throw "$What failed (exit code $LASTEXITCODE). Nothing was published." }
}

# Text from the repository (commit messages, names, paths) can hold terminal control codes. Show them as ?.
function Format-Safe([string]$Text) {
    return ($Text -replace '[\p{Cc}\p{Cf}]', '?')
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
    foreach ($part in $Path.Split('/')) { if ($part.StartsWith('.git', [StringComparison]::Ordinal) -or $part -ceq 'bin') { return $false } }
    return $true
}

function New-OrdinalSet { return New-Object 'Collections.Generic.Dictionary[string,string]' ([StringComparer]::Ordinal) }

$RepoDir = Split-Path -Parent $PSScriptRoot
$outputEncoding = [Console]::OutputEncoding
[Console]::OutputEncoding = New-Object Text.UTF8Encoding $false
$dir = Join-Path ([IO.Path]::GetTempPath()) ("kanon-release-" + [guid]::NewGuid().ToString('N'))
$refMain = 'refs/kanon-publish/main'
$refTag = 'refs/kanon-publish/tag'
$keyText = $null
try {
    # 0. The signing tools are this checkout's own committed files, and Docker runs on this computer.
    $dirty = (git -C $RepoDir status --porcelain -- bin | Out-String).Trim()
    Assert-Exit 'git status'
    if ($dirty) { throw "bin/ has uncommitted changes. Read them, then commit or discard them first: $((($dirty -split '\r?\n') | ForEach-Object { Format-Safe $_.Trim() }) -join ', ')" }
    if ($env:DOCKER_HOST -or $env:DOCKER_CONTEXT) { throw 'DOCKER_HOST or DOCKER_CONTEXT is set. The key must not leave this computer; unset them first.' }
    $dockerHost = (docker context inspect --format '{{.Endpoints.docker.Host}}' | Out-String).Trim()
    Assert-Exit 'Docker (is Docker Desktop running?)'
    if ($dockerHost -notmatch '^(npipe|unix)://') { throw "Docker points at $dockerHost, not this computer. Switch to the local context (docker context use desktop-linux)." }
    docker version --format '{{.Server.Version}}' | Out-Null
    Assert-Exit 'Docker (is Docker Desktop running?)'

    # 1. The tag on GitHub must be the commit you tagged here, and that commit must be on main.
    $local = (git -C $RepoDir rev-parse --verify --quiet "refs/tags/${Tag}^{commit}" | Out-String).Trim()
    if (-not $local) { throw "There is no local tag $Tag. Tag the commit you mean to release here, push the tag, then run this again." }
    git -C $RepoDir fetch --no-tags --quiet $RepoUrl "+refs/heads/main:$refMain" "+refs/tags/${Tag}:$refTag"
    Assert-Exit "Fetching main and $Tag from GitHub"
    $commit = (git -C $RepoDir rev-parse "${refTag}^{commit}" | Out-String).Trim()
    Assert-Exit 'Reading the tagged commit'
    if ($commit -cne $local) { throw "$Tag on GitHub is $commit, but your local $Tag is $local. Someone moved the tag. Not signing it." }
    git -C $RepoDir merge-base --is-ancestor $commit $refMain
    if ($LASTEXITCODE -ne 0) { throw "$Tag ($commit) is not on main. Not signing it." }
    $previous = (git -C $RepoDir describe --tags --abbrev=0 --match 'v[0-9]*' "${commit}^" 2>$null | Out-String).Trim()

    # 2. The draft: made by GitHub Actions for this tag, holding only the zip.
    $release = gh release view $Tag -R $Repo --json isDraft,isPrerelease,author,assets,tagName | ConvertFrom-Json
    Assert-Exit "Reading the $Tag release"
    if ($release.tagName -cne $Tag) { throw "GitHub returned release $($release.tagName), not $Tag." }
    if (-not $release.isDraft) { throw "$Tag is already published." }
    if ($release.author.login -cne 'github-actions[bot]') { throw "$Tag was not made by GitHub Actions (author: $(Format-Safe $release.author.login)). Not signing it." }
    if ([bool]$release.isPrerelease -ne $IsPrerelease) { throw "$Tag should be a $(if ($IsPrerelease) { 'pre-release' } else { 'normal release' }), but the draft is not." }
    $names = @($release.assets | ForEach-Object { $_.name })
    if ($names.Count -ne 1 -or $names[0] -cne $Zip) { throw "The draft should hold only $Zip. It holds: $(Format-Safe ($names -join ', '))" }

    New-Item -ItemType Directory -Path $dir | Out-Null
    gh release download $Tag -R $Repo -p $Zip -D $dir
    Assert-Exit "Downloading $Zip"
    $zipPath = Join-Path $dir $Zip
    $zipBytes = [IO.File]::ReadAllBytes($zipPath)
    $sha = (Get-FileHash $zipPath -Algorithm SHA256).Hash.ToLower()

    # 3a. A plain zip: one end-of-archive record, at the very end, with no comment. No room for a
    # second directory that another unzip tool might read instead.
    $eocd = 0
    for ($i = 0; $i -le $zipBytes.Length - 4; $i++) {
        if ($zipBytes[$i] -eq 0x50 -and $zipBytes[$i + 1] -eq 0x4B -and $zipBytes[$i + 2] -eq 0x05 -and $zipBytes[$i + 3] -eq 0x06) { $eocd++ }
    }
    $end = $zipBytes.Length - 22
    if ($eocd -ne 1 -or $end -lt 0 -or $zipBytes[$end] -ne 0x50 -or $zipBytes[$end + 1] -ne 0x4B -or $zipBytes[$end + 2] -ne 0x05 -or $zipBytes[$end + 3] -ne 0x06) {
        throw "$Zip is not a plain zip (end-of-archive records: $eocd). Not signing it."
    }

    # 3b. Every file in the zip must be the file in the tagged commit, and nothing else.
    $expected = New-OrdinalSet
    $folders = New-OrdinalSet
    $folders["$Slug/"] = ''
    $tree = (git -C $RepoDir ls-tree -r -z --full-tree $commit | Out-String)
    Assert-Exit 'Listing the tagged commit'
    foreach ($record in $tree.Split([char]0)) {
        if ($record.Trim() -eq '') { continue }
        $tab = $record.IndexOf("`t")
        $meta = $record.Substring(0, $tab).Trim().Split(' ')
        $path = $record.Substring($tab + 1)
        if (-not (Test-Shipped $path)) { continue }
        if ($meta[0] -cne '100644' -and $meta[0] -cne '100755') { throw "$(Format-Safe $path) in the tagged commit is not a plain file (mode $($meta[0]))." }
        $expected["$Slug/$path"] = $meta[2]
        $parts = $path.Split('/')
        for ($n = 1; $n -lt $parts.Count; $n++) { $folders["$Slug/$(($parts[0..($n - 1)]) -join '/')/"] = '' }
    }
    if ($expected.Count -eq 0) { throw 'The tagged commit has no files to ship.' }

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $seen = New-OrdinalSet
    $main = $null
    $archive = [IO.Compression.ZipFile]::OpenRead($zipPath)
    try {
        foreach ($entry in $archive.Entries) {
            $name = $entry.FullName
            if ($name.EndsWith('/')) {
                if ($entry.Length -ne 0 -or -not $folders.ContainsKey($name)) { throw "Unexpected folder entry in the zip: $(Format-Safe $name)" }
                continue
            }
            if ($seen.ContainsKey($name)) { throw "The zip holds $(Format-Safe $name) twice." }
            if (-not $expected.ContainsKey($name)) { throw "The zip holds $(Format-Safe $name), which is not in the tagged commit." }
            $stream = $entry.Open()
            $buffer = New-Object IO.MemoryStream
            try { $stream.CopyTo($buffer) } finally { $stream.Dispose() }
            $bytes = $buffer.ToArray()
            if ((Get-GitBlobId $bytes) -cne $expected[$name]) { throw "$(Format-Safe $name) in the zip differs from the tagged commit." }
            $seen[$name] = ''
            if ($name -ceq "$Slug/$Slug.php") { $main = (New-Object Text.UTF8Encoding $false).GetString($bytes) }
        }
    } finally { $archive.Dispose() }
    $missing = @($expected.Keys | Where-Object { -not $seen.ContainsKey($_) })
    if ($missing.Count -gt 0) { throw "The zip is missing: $(Format-Safe ($missing -join ', '))" }
    if ($null -eq $main) { throw "The zip has no $Slug/$Slug.php." }

    $header = [regex]::Match($main, '(?m)^\s*\*\s*Version:\s*(\S+)').Groups[1].Value
    $constant = [regex]::Match($main, "define\( 'KANON_CONNECTOR_VERSION', '([^']+)' \)").Groups[1].Value
    $publicKey = [regex]::Match($main, "define\( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY', '([A-Za-z0-9+/=]+)' \)").Groups[1].Value
    if ($header -cne $Version -or $constant -cne $Version) { throw "The zip says version $(Format-Safe $header) / $(Format-Safe $constant), not $Version." }
    if (-not $publicKey) { throw "The zip has no KANON_CONNECTOR_UPDATE_PUBLIC_KEY, so stores could not verify it." }
    $rotation = $WithLegacy -and ($publicKey -cne $LegacyPublicKey)

    Write-Host ""
    Write-Host "Release   $Tag (draft made by GitHub Actions$(if ($IsPrerelease) { ', pre-release: beta-channel stores only' }))"
    Write-Host "Commit    $commit, on main, same as your local tag"
    Write-Host "Zip       $($seen.Count) files, each identical to that commit"
    Write-Host "SHA-256   $sha"
    Write-Host "Key       $publicKey (public key in this release)"
    if ($rotation) { Write-Host "          KEY ROTATION: 1.2.1 stores trust $LegacyPublicKey. You will need both keys." -ForegroundColor Yellow }
    Write-Host "Signs     .v2.sig$(if ($WithLegacy) { ' and .sig (for stores on 1.2.1 and older)' } else { ' only' })"
    Write-Host ""
    if ($previous) {
        Write-Host "Commits since ${previous}:"
        git -C $RepoDir log --no-color --format='  %h %an: %s' "$previous..$commit" | ForEach-Object { Write-Host (Format-Safe $_) }
        $tools = @(git -C $RepoDir diff --name-only "$previous" $commit -- bin .github | ForEach-Object { Format-Safe $_ })
        if ($tools.Count -gt 0) { Write-Host "Release tooling changed since ${previous}: $($tools -join ', '). Read it before you go on." -ForegroundColor Yellow }
        Write-Host ""
    }
    if ((Read-Host 'Type publish to sign and publish this release') -cne 'publish') { Write-Host 'Stopped. Nothing was signed.'; return }

    # 4. Sign in a container with no network, the zip and bin/ mounted read-only, the key on standard input.
    $prompt = if ($rotation) { 'Paste the NEW signing key (matches the public key in this release)' } else { 'Paste the Kanon Connector signing key' }
    $secure = Read-Host $prompt -AsSecureString
    $keyText = [Net.NetworkCredential]::new('', $secure).Password
    $secure.Dispose()
    if ($rotation) {
        $secureOld = Read-Host 'Paste the OLD signing key (the one 1.2.1 stores trust)' -AsSecureString
        $keyText = $keyText + "`n" + [Net.NetworkCredential]::new('', $secureOld).Password
        $secureOld.Dispose()
    }
    $bin = $PSScriptRoot
    $signed = @($keyText | docker run -i --rm --network none -v "${dir}:/r:ro" -v "${bin}:/kanon-bin:ro" $PhpImage php /kanon-bin/sign.php "/r/$Zip" $Version)
    $signExit = $LASTEXITCODE
    $keyText = $null
    if ($signExit -ne 0) { throw 'Signing failed. Nothing was published.' }
    $lines = @($signed | ForEach-Object { "$_".Trim() } | Where-Object { $_ })
    if ($lines.Count -ne 3) { throw 'Signing did not return the expected three lines. Nothing was published.' }
    if ($lines[0] -cne $sha) { throw 'The file that was signed is not the file that was checked. Nothing was published.' }
    $legacySig = $lines[1]
    $v2Sig = $lines[2]

    # 5. The signatures must check out against the keys stores hold.
    $verifyArgs = @("/r/$Zip", $Version, $publicKey, $v2Sig)
    if ($WithLegacy) { $verifyArgs += @($LegacyPublicKey, $legacySig) }
    docker run --rm --network none -v "${dir}:/r:ro" -v "${bin}:/kanon-bin:ro" $PhpImage php /kanon-bin/verify.php @verifyArgs
    if ($LASTEXITCODE -ne 0) { throw 'That key does not match the public key stores check against. Nothing was published.' }

    # 6. Make sure the draft still holds the zip that was signed, then upload and publish.
    $recheck = Join-Path $dir 'recheck'
    New-Item -ItemType Directory -Path $recheck | Out-Null
    gh release download $Tag -R $Repo -p $Zip -D $recheck
    Assert-Exit "Downloading $Zip again"
    if ((Get-FileHash (Join-Path $recheck $Zip) -Algorithm SHA256).Hash.ToLower() -cne $sha) { throw "$Zip on the draft changed while signing. Nothing was published." }

    $uploads = @()
    $v2Path = Join-Path $dir "$Zip.v2.sig"
    [IO.File]::WriteAllText($v2Path, $v2Sig + "`n")
    $uploads += $v2Path
    if ($WithLegacy) {
        $legacyPath = Join-Path $dir "$Zip.sig"
        [IO.File]::WriteAllText($legacyPath, $legacySig + "`n")
        $uploads += $legacyPath
    }
    gh release upload $Tag @uploads -R $Repo
    Assert-Exit 'Uploading the signatures'
    if ($IsPrerelease) {
        gh release edit $Tag -R $Repo --draft=false --prerelease --latest=false | Out-Null
    } else {
        gh release edit $Tag -R $Repo --draft=false --latest | Out-Null
    }
    Assert-Exit 'Publishing the release'
    Write-Host "Published $Tag. Stores find it on WordPress's next update check (within 12 hours)."
} finally {
    $keyText = $null
    Remove-Item -Recurse -Force $dir -ErrorAction SilentlyContinue
    git -C $RepoDir update-ref -d $refMain 2>$null
    git -C $RepoDir update-ref -d $refTag 2>$null
    [Console]::OutputEncoding = $outputEncoding
}
