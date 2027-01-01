<#
    Prints the receipts sent from the SeaHum delivery app on the receipt printer of this computer.

    setup   connects this computer with the code shown in the app, and starts with Windows
    test    prints one sample Arabic receipt, without the server
    run     waits for receipts (started by setup)
    remove  stops it and takes it off this computer
#>
param(
    [ValidateSet('setup', 'test', 'run', 'remove')]
    [string] $Mode = 'run',
    [string] $ServerUrl = 'https://shop.sea-hum.store',
    # For trying it with no printer: the bytes go to this folder instead.
    [string] $OutputFolder = '',
    [string] $InstallFolder = (Join-Path $env:LOCALAPPDATA 'SeaHumPrint')
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
Add-Type -AssemblyName System.Drawing, System.Windows.Forms, Microsoft.VisualBasic

$Title = 'SeaHum - طباعة الإيصالات'
$ConfigPath = Join-Path $InstallFolder 'config.json'
$LogPath = Join-Path $InstallFolder 'log.txt'
$ShortcutPath = Join-Path ([Environment]::GetFolderPath('Startup')) 'SeaHumPrint.lnk'
$SignalSeconds = 3
$HeartbeatSeconds = 120
$PrintDots = 576

Add-Type -ReferencedAssemblies System.Drawing -TypeDefinition @'
using System;
using System.ComponentModel;
using System.Drawing;
using System.Drawing.Imaging;
using System.IO;
using System.Runtime.InteropServices;

public static class SeaHumReceipt
{
    const int BandRows = 128;
    const int BottomMarginRows = 24;

    /// The middle of the picture as ESC/POS raster bands, cut after the last printed row.
    public static byte[] ToEscPos(string imagePath, int dots, out bool touchesBottom)
    {
        using (Bitmap source = new Bitmap(imagePath))
        {
            if (source.Width < dots) throw new InvalidOperationException("Receipt picture is too narrow.");
            int left = (source.Width - dots) / 2;
            int height = source.Height;
            int rowBytes = dots / 8;
            byte[] bits = new byte[rowBytes * height];
            int lastInkRow = -1;
            BitmapData data = source.LockBits(new Rectangle(0, 0, source.Width, height), ImageLockMode.ReadOnly, PixelFormat.Format32bppArgb);
            try
            {
                byte[] row = new byte[data.Stride];
                for (int y = 0; y < height; y++)
                {
                    Marshal.Copy(new IntPtr(data.Scan0.ToInt64() + (long)y * data.Stride), row, 0, data.Stride);
                    for (int x = 0; x < dots; x++)
                    {
                        int at = (left + x) * 4;
                        int light = (row[at] * 114 + row[at + 1] * 587 + row[at + 2] * 299) / 1000;
                        if (light < 150)
                        {
                            bits[y * rowBytes + x / 8] |= (byte)(0x80 >> (x % 8));
                            lastInkRow = y;
                        }
                    }
                }
            }
            finally { source.UnlockBits(data); }
            if (lastInkRow < 0) throw new InvalidOperationException("Receipt picture is empty.");
            touchesBottom = lastInkRow >= height - 10;
            int rows = Math.Min(height, lastInkRow + 1 + BottomMarginRows);

            using (MemoryStream output = new MemoryStream())
            {
                output.Write(new byte[] { 0x1B, 0x40 }, 0, 2);
                for (int start = 0; start < rows; start += BandRows)
                {
                    int count = Math.Min(BandRows, rows - start);
                    output.Write(new byte[] { 0x1D, 0x76, 0x30, 0, (byte)rowBytes, 0, (byte)(count % 256), (byte)(count / 256) }, 0, 8);
                    output.Write(bits, start * rowBytes, count * rowBytes);
                }
                // Feed to the cutter, then partial cut.
                output.Write(new byte[] { 0x1D, 0x56, 0x42, 0 }, 0, 4);
                return output.ToArray();
            }
        }
    }

    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    class DocInfo { public string Name; public string OutputFile; public string DataType; }

    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern bool OpenPrinter(string name, out IntPtr printer, IntPtr defaults);
    [DllImport("winspool.drv", SetLastError = true)] static extern bool ClosePrinter(IntPtr printer);
    [DllImport("winspool.drv", CharSet = CharSet.Unicode, SetLastError = true)] static extern int StartDocPrinter(IntPtr printer, int level, [In] DocInfo info);
    [DllImport("winspool.drv", SetLastError = true)] static extern bool EndDocPrinter(IntPtr printer);
    [DllImport("winspool.drv", SetLastError = true)] static extern bool WritePrinter(IntPtr printer, byte[] bytes, int count, out int written);
    [DllImport("kernel32.dll")] static extern uint SetThreadExecutionState(uint flags);

    /// Sends the bytes untouched by the driver and returns the Windows print job number.
    public static int SendRaw(string printerName, string documentName, byte[] bytes)
    {
        IntPtr printer;
        if (!OpenPrinter(printerName, out printer, IntPtr.Zero)) throw new Win32Exception(Marshal.GetLastWin32Error());
        try
        {
            int job = StartDocPrinter(printer, 1, new DocInfo { Name = documentName, DataType = "RAW" });
            if (job == 0) throw new Win32Exception(Marshal.GetLastWin32Error());
            int written;
            bool isWritten = WritePrinter(printer, bytes, bytes.Length, out written);
            int error = Marshal.GetLastWin32Error();
            EndDocPrinter(printer);
            if (!isWritten || written != bytes.Length) throw new Win32Exception(error);
            return job;
        }
        finally { ClosePrinter(printer); }
    }

    public static void KeepAwake() { SetThreadExecutionState(0x80000001); }
}
'@

function Write-Log([string] $Text) {
    if (-not (Test-Path $InstallFolder)) { return }
    if ((Test-Path $LogPath) -and (Get-Item $LogPath).Length -gt 1MB) { Move-Item $LogPath "$LogPath.old" -Force }
    Add-Content -Path $LogPath -Value ('{0:yyyy-MM-dd HH:mm:ss}  {1}' -f (Get-Date), $Text) -Encoding UTF8
}

function Show-Message([string] $Text, [string] $Icon = 'Information', [string] $Buttons = 'OK') {
    $options = [Windows.Forms.MessageBoxOptions]'RightAlign, RtlReading'
    return [Windows.Forms.MessageBox]::Show($Text, $Title, $Buttons, $Icon, 'Button1', $options)
}

function Get-BrowserPath {
    foreach ($root in ${env:ProgramFiles(x86)}, $env:ProgramFiles, $env:LOCALAPPDATA) {
        foreach ($path in 'Microsoft\Edge\Application\msedge.exe', 'Google\Chrome\Application\chrome.exe') {
            if ($root -and (Test-Path (Join-Path $root $path))) { return Join-Path $root $path }
        }
    }
    throw 'Edge or Chrome was not found.'
}

function ConvertTo-ReceiptBytes([string] $Html) {
    $work = Join-Path $env:TEMP ('seahum-' + [Guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory $work | Out-Null
    try {
        $page = Join-Path $work 'receipt.html'
        $image = Join-Path $work 'receipt.png'
        [IO.File]::WriteAllText($page, $Html, (New-Object Text.UTF8Encoding $false))
        $scale = ($PrintDots / (72 / 25.4 * 96)).ToString('0.####', [Globalization.CultureInfo]::InvariantCulture)
        # Tall enough for most orders; a longer one is drawn again on a taller page.
        foreach ($height in 2500, 7500) {
            $arguments = '--headless=new', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--disable-extensions',
                "--force-device-scale-factor=$scale", "--window-size=600,$height", "--user-data-dir=`"$work\browser`"",
                "--screenshot=`"$image`"", ('"' + ([Uri] $page).AbsoluteUri + '"')
            $browser = Start-Process (Get-BrowserPath) -ArgumentList $arguments -PassThru -WindowStyle Hidden
            if (-not $browser.WaitForExit(40000)) { $browser.Kill(); throw 'Drawing the receipt took too long.' }
            if (-not (Test-Path $image)) { throw 'The browser did not draw the receipt.' }
            $touchesBottom = $false
            $bytes = [SeaHumReceipt]::ToEscPos($image, $PrintDots, [ref] $touchesBottom)
            if (-not $touchesBottom) { return , $bytes }
        }
        throw 'The receipt is too long.'
    }
    finally {
        # Customer details never stay on the disk.
        foreach ($attempt in 1..5) {
            Remove-Item $work -Recurse -Force -ErrorAction SilentlyContinue
            if (-not (Test-Path $work)) { break }
            Start-Sleep -Milliseconds 400
        }
    }
}

<# Returns nothing when printed, or the reason it was not. #>
function Send-Receipt([byte[]] $Bytes, [string] $PrinterName, [string] $Name) {
    if ($OutputFolder) {
        [IO.File]::WriteAllBytes((Join-Path $OutputFolder "$Name.bin"), $Bytes)
        return
    }
    $jobId = [SeaHumReceipt]::SendRaw($PrinterName, $Name, $Bytes)
    foreach ($second in 1..40) {
        Start-Sleep -Milliseconds 750
        if (-not (Get-PrintJob -PrinterName $PrinterName -ErrorAction Stop | Where-Object Id -eq $jobId)) { return }
    }
    # Left in the queue it would come out by surprise later.
    Get-PrintJob -PrinterName $PrinterName | Where-Object Id -eq $jobId | Remove-PrintJob
    return 'printer_not_ready'
}

function Select-ReceiptPrinter {
    if ($OutputFolder) { return 'file' }
    $names = @(Get-Printer | Where-Object { $_.Name -notmatch 'PDF|XPS|Fax|OneNote' } | ForEach-Object Name)
    if (-not $names) {
        Show-Message "مفيش برنتر متعرّفة على الجهاز ده.`nوصّل البرنتر واتأكد إنها بتطبع من الويندوز، وبعدين جرّب تاني." 'Warning' | Out-Null
        exit 1
    }
    $likely = @($names | Where-Object { $_ -match 'XP-|Xprinter|80|POS|Receipt' })
    if ($likely.Count -eq 1) { return $likely[0] }
    if ($names.Count -eq 1) { return $names[0] }
    $list = for ($index = 0; $index -lt $names.Count; $index++) { '{0} - {1}' -f ($index + 1), $names[$index] }
    $answer = [Microsoft.VisualBasic.Interaction]::InputBox("اكتب رقم برنتر الإيصالات:`n`n" + ($list -join "`n"), $Title, '1')
    $number = 0
    if (-not [int]::TryParse($answer, [ref] $number) -or $number -lt 1 -or $number -gt $names.Count) { exit 1 }
    return $names[$number - 1]
}

function Test-Receipt {
    $printer = Select-ReceiptPrinter
    $html = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'sample-receipt.html'), [Text.Encoding]::UTF8)
    $reason = Send-Receipt -Bytes (ConvertTo-ReceiptBytes $html) -PrinterName $printer -Name 'SeaHum test'
    if ($OutputFolder) { return }
    if ($reason) {
        Show-Message "البرنتر ما طبعتش: $printer`nاتأكد إنها شغالة وفيها ورق والغطا مقفول." 'Warning' | Out-Null
    } else {
        Show-Message "ورقة التجربة اتبعتت للبرنتر: $printer`nاتأكد إن العربي واضح والورقة اتقصت." | Out-Null
    }
}

function Stop-RunningCopies {
    Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe'" |
        Where-Object { $_.ProcessId -ne $PID -and $_.CommandLine -like "*$InstallFolder*SeaHumPrint.ps1*-Mode run*" } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
}

function Install-Station {
    $printer = Select-ReceiptPrinter
    $code = ([Microsoft.VisualBasic.Interaction]::InputBox("افتح تطبيق المندوب بحساب أدمن:`nالحساب > طباعة الإيصالات > وصّل كمبيوتر`n`nواكتب الكود هنا:", $Title) -replace '\D', '')
    if (-not $code) { exit 1 }
    try {
        $connection = Invoke-RestMethod "$ServerUrl/api/v2/print-station/pair" -Method Post -ContentType 'application/json' -Headers @{ Accept = 'application/json' } -Body (@{ code = $code; name = $env:COMPUTERNAME } | ConvertTo-Json)
    } catch {
        Show-Message "الكود غلط أو عدى عليه 10 دقايق، أو مفيش نت.`nهات كود جديد من التطبيق وجرّب تاني." 'Warning' | Out-Null
        exit 1
    }
    $keepAwake = (Show-Message "تحب اللاب توب ما يدخلش في وضع السكون لوحده طول ما برنامج الطباعة شغال؟`nقفل غطا اللاب توب ممكن يوقفه برضه." 'Question' 'YesNo') -eq 'Yes'

    Stop-RunningCopies
    New-Item -ItemType Directory $InstallFolder -Force | Out-Null
    if ($PSScriptRoot -ne $InstallFolder) { Copy-Item (Join-Path $PSScriptRoot '*') $InstallFolder -Recurse -Force }
    @{
        server = $ServerUrl
        signal = $connection.signal_url
        printer = $printer
        keepAwake = $keepAwake
        # Readable only by this Windows account.
        token = $connection.token | ConvertTo-SecureString -AsPlainText -Force | ConvertFrom-SecureString
    } | ConvertTo-Json | Set-Content $ConfigPath -Encoding UTF8

    $shortcut = (New-Object -ComObject WScript.Shell).CreateShortcut($ShortcutPath)
    $shortcut.TargetPath = "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
    $shortcut.Arguments = "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$InstallFolder\SeaHumPrint.ps1`" -Mode run"
    $shortcut.WindowStyle = 7
    $shortcut.Save()
    Start-Process $ShortcutPath
    Show-Message "تمام، الجهاز اتوصل وهيطبع على: $printer`nالبرنامج هيشتغل لوحده كل ما الويندوز يفتح." | Out-Null
}

function Uninstall-Station {
    Stop-RunningCopies
    Remove-Item $ShortcutPath -ErrorAction SilentlyContinue
    foreach ($file in 'config.json', 'log.txt', 'log.txt.old', 'SeaHumPrint.ps1', 'sample-receipt.html', 'install.bat', 'test-print.bat', 'uninstall.bat') {
        Remove-Item (Join-Path $InstallFolder $file) -ErrorAction SilentlyContinue
    }
    Show-Message 'برنامج الطباعة اتشال من الجهاز.' | Out-Null
}

function Get-Signal([string] $Url) {
    return [string] (Invoke-WebRequest "$($Url)?t=$([DateTime]::UtcNow.Ticks)" -UseBasicParsing -TimeoutSec 15).Content
}

function Send-Result([string] $Url, [hashtable] $Headers, [hashtable] $Result) {
    foreach ($wait in 0, 3, 10, 30) {
        Start-Sleep -Seconds $wait
        try {
            Invoke-RestMethod $Url -Method Post -ContentType 'application/json' -Headers $Headers -Body ($Result | ConvertTo-Json) -TimeoutSec 20 | Out-Null
            return
        } catch { Write-Log "Result not sent: $($_.Exception.Message)" }
    }
}

function Receive-WaitingReceipts($Config, [hashtable] $Headers) {
    while ($true) {
        $job = (Invoke-RestMethod "$($Config.server)/api/v2/print-station/jobs/next" -Method Post -Headers $Headers -TimeoutSec 30).job
        if (-not $job) { return }
        try {
            $reason = Send-Receipt -Bytes (ConvertTo-ReceiptBytes $job.html) -PrinterName $Config.printer -Name "receipt-$($job.order_id)"
        } catch {
            Write-Log "Order $($job.order_id): $($_.Exception.Message)"
            $reason = 'printer_error'
        }
        Write-Log "Order $($job.order_id): $(if ($reason) { $reason } else { 'printed' })"
        $result = if ($reason) { @{ printed = $false; reason = $reason } } else { @{ printed = $true } }
        Send-Result -Url "$($Config.server)/api/v2/print-station/jobs/$($job.id)/result" -Headers $Headers -Result $result
    }
}

function Start-Station {
    $isFirst = $false
    $mutex = New-Object Threading.Mutex($true, 'SeaHumPrintStation', [ref] $isFirst)
    if (-not $isFirst) { return }
    $config = Get-Content $ConfigPath -Raw -Encoding UTF8 | ConvertFrom-Json
    $token = (New-Object Management.Automation.PSCredential 'station', ($config.token | ConvertTo-SecureString)).GetNetworkCredential().Password
    $headers = @{ Authorization = "Bearer $token"; Accept = 'application/json' }
    $lastSignal = ''
    $lastCall = [DateTime]::MinValue
    Write-Log 'Started'
    while ($true) {
        $wait = $SignalSeconds
        try {
            if ($config.keepAwake) { [SeaHumReceipt]::KeepAwake() }
            $isHeartbeatDue = ([DateTime]::UtcNow - $lastCall).TotalSeconds -ge $HeartbeatSeconds
            # Read before asking for receipts, so one sent meanwhile is noticed on the next turn.
            $signal = try { Get-Signal $config.signal } catch { $null }
            if ($null -eq $signal) { $wait = 30 }
            if ($isHeartbeatDue -or ($signal -and $signal -ne $lastSignal)) {
                Receive-WaitingReceipts $config $headers
                $lastCall = [DateTime]::UtcNow
                if ($signal) { $lastSignal = $signal }
            }
        } catch {
            if ($_.Exception.Response -and [int] $_.Exception.Response.StatusCode -eq 401) {
                Write-Log 'Disconnected from the app'
                Show-Message "الجهاز ده اتفصل من التطبيق ومش هيطبع.`nعشان ترجّعه شغّل install.bat تاني." 'Warning' | Out-Null
                return
            }
            Write-Log $_.Exception.Message
            $wait = 20
        }
        Start-Sleep -Seconds $wait
    }
}

try {
    switch ($Mode) {
        'setup' { Install-Station }
        'test' { Test-Receipt }
        'remove' { Uninstall-Station }
        'run' { Start-Station }
    }
} catch {
    Write-Log $_.Exception.Message
    if ($Mode -eq 'run' -or $OutputFolder) { throw }
    Show-Message "حصلت مشكلة:`n$($_.Exception.Message)" 'Error' | Out-Null
    exit 1
}
