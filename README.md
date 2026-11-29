# Kiosk ID VisitorLog

A local, single-kiosk visitor check-in app for a USB keyboard-mode PDF417 scanner and AAMVA-format driver's licenses or ID cards. Configure the scanner to send the decoded text with field line breaks intact, without a Tab suffix. Click the scanner input if it doesn't have focus.

## Start the kiosk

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
