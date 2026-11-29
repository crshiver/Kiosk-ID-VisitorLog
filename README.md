# Kiosk ID VisitorLog

A local, single-kiosk visitor check-in app for a USB keyboard-mode PDF417 scanner and AAMVA-format driver's licenses or ID cards. Configure the scanner to send the decoded text with field line breaks intact, without a Tab suffix. Click the scanner input if it doesn't have focus.

## Host on aaPanel (browser-only K2, no terminal)

**Scan options:** For a built-in reader, select PDF417 and keyboard/HID (keyboard wedge) output in the device settings, then scan into the focused input. For a browser-accessible camera, choose **Use camera** and allow camera access. Use HTTPS (or localhost). Aim at the whole stacked barcode on the back of the ID, avoiding glare. A successful camera read opens visit details automatically; it does not check anyone in until they confirm. The self-hosted ZXing decoder (`@zxing/library` 0.21.3, license in `public/zxing/LICENSE`) processes frames on-device. No camera images are saved or uploaded. Camera access stops on a read, cancellation, timeout, or when the page is hidden. A proprietary scanner that exposes neither keyboard input nor a camera requires its manufacturer's integration.

The K2 only needs a browser and its scanner in keyboard-input mode. The PHP site writes an actual `.xlsx` workbook on your web server. No Python, Composer, URL rewrite rules, or database required.

1. Point a dedicated subdomain (for example `visitors.example.com`) to your server. In aaPanel **Website → Add site**, choose that domain and a supported **PHP 8.x** version. In **App Store → installed PHP → Extensions**, enable **zip** (`ZipArchive`). Set PHP's `date.timezone` to the reception desk's time zone, e.g. `America/New_York`.
2. In **Create from Git**, use `https://github.com/crshiver/Kiosk-ID-VisitorLog.git` and branch `main-1`. The checkout includes an empty `data` folder. Give the site's PHP user (usually `www`) write access to **data only** if needed; do not make it world-writable. Keep this directory when updating the deployment and back it up separately from Git.
3. In the site's **Site directory** settings, set **Running directory** to **`/public`** and save. The site's `index.php` is inside `public`; the `data` folder must stay **outside** it. Leave PHP's directory restriction set to the site directory so PHP can read the parent files. Do not use the project root as a public directory on another site.
4. In **SSL**, issue a certificate and enable **Force HTTPS**. Protect the **entire site** using aaPanel's password-protected access/directory guard or restrict it to the kiosk's network at the web server. Test that an unauthorized browser cannot load it. Do not enter real IDs before enabling these controls.
5. Open the site on the K2. On first load it initializes `data/visitors.xlsx` with column headers and generates a random `data/staff-key.txt`. If `data` is missing, PHP tries to create it. If setup fails, check PHP zip support and folder permissions. Paste the fictional scan below and complete check-in, then test the scanner.

**Staff download:** On a staff device, open `https://visitors.example.com/?api=download` (substitute your domain). Copy the key from aaPanel **Files → data → staff-key.txt**, paste it into the form, and select **Download visitors.xlsx**. Keep the key off the kiosk. To rotate it, delete the key file in aaPanel and reload the home page. The workbook itself is never served from `/data/visitors.xlsx`.

Edit the `REASONS` list in `hosted.php` via File Manager to customize the dropdown; retain `Other`. Download a copy of the workbook for reporting; do not replace the live log with an edited workbook. Archive it periodically between check-ins: subsequent visits create a fresh file if it is absent. Set a retention period for logs and backups. Each raw scan may contain a home address and date of birth.

## Start the kiosk locally (Python alternative)

With Python 3.9+ installed, run from this folder:

```sh
python -m venv .venv
# Linux/macOS:
source .venv/bin/activate
# Windows PowerShell instead: .\.venv\Scripts\Activate.ps1
python -m pip install -r requirements.txt
python kiosk.py
```

Open **http://127.0.0.1:8000** on the same computer. Scan the barcode, click **Continue**, verify the displayed name, choose a visit reason (or type one under **Other**), and click **Check in**. Cancel to start over if the name is wrong. The form clears after submission or 90 seconds of inactivity. Edit `REASONS` in `kiosk.py` and restart to change the menu; keep `Other` for free text.

For a scanner-free trial, paste this fictional scan into the input (completing check-in creates a real log row):

```text
DLDAQ00042
DCSExample
DACSam
```

## Workbook

`data/visitors.xlsx` is created on the first completed visit. Each row contains the visitor's name, ID number (stored as text to retain leading zeros), kiosk-local date and time when scanner input began, visit reason, and the complete text received by the form as a JSON string so line breaks and control characters remain inspectable. This is decoded scanner text, not a byte-for-byte barcode image or payload.

Use one running server per workbook. Open a copy for reporting; Excel may lock the live file or overwrite new rows if someone saves an older view. The workbook is not downloadable from the kiosk UI. The debug column can include addresses and birth dates: restrict filesystem access to staff and set a retention period for the file and its backups.

Run `python -m unittest` to verify Excel logging using temporary synthetic records.
