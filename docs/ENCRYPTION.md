# Encryption and Decryption

How backup files are encrypted, how to get them back, and what to check when something goes wrong.

- [Quick reference](#quick-reference)
- [Setup](#setup)
- [How encryption works](#how-encryption-works)
- [Encrypting: `backup:zip`](#encrypting-backupzip)
- [Decrypting: `backup:decrypt`](#decrypting-backupdecrypt)
- [Google Drive: one file at a time](#google-drive-one-file-at-a-time)
- [Recovering files without this project](#recovering-files-without-this-project)
- [Security notes](#security-notes)
- [Known problems](#known-problems)
- [Troubleshooting](#troubleshooting)

## Quick reference

| Task | Command |
|---|---|
| Encrypt pending files into one ZIP | `php artisan backup:zip` |
| Encrypt everything that is pending | `php artisan backup:zip --max-batches=0` |
| Decrypt a ZIP into a new folder beside it | `php artisan backup:decrypt "<zip>"` |
| Decrypt a ZIP into a chosen folder | `php artisan backup:decrypt "<zip>" --output="<folder>"` |
| Encrypt and upload files to Google Drive | `php artisan gdrive:upload` |
| Download from Google Drive and decrypt | `php artisan gdrive:download` |

If PHP's `zip` extension is off, add `-d extension=zip` straight after `php`.

> **Back up `ENCRYPTION_KEY` somewhere other than this machine.** Without it, no backup can be decrypted. It is not stored in the ZIPs, the database or Git.

## Setup

### PHP extensions

`openssl` is needed for all encryption and `zip` for the two ZIP commands. Check both with:

```bash
php -m
```

To enable `zip` permanently, change `;extension=zip` to `extension=zip` in `php.ini` (`php --ini` shows which file is loaded).

### Environment variables

These are read from `.env`. The first two are not in `.env.example`, so add them by hand on a new machine.

| Variable | Purpose |
|---|---|
| `ENCRYPTION_KEY` | Required. 32 random bytes, base64 encoded. |
| `ZIP_OUTPUT_PATH` | Where `backup:zip` writes. If empty, the project root is used. |
| `BACKUP_STORAGE_PATH` | Where the original files are. Used to queue files and to build Google Drive paths. |
| `BACKUP_DOWNLOAD_PATH` | Where `gdrive:download` saves files. |

### Creating a key

Only do this for a brand new installation:

```bash
php -r "echo base64_encode(random_bytes(32));"
```

```dotenv
ENCRYPTION_KEY="<the output>"
```

**Do not replace the key once backups exist.** Nothing records which key encrypted a file, so older backups need the older key. If you must change it, keep the old key and note which ZIPs it belongs to.

`ENCRYPTION_KEY` is separate from Laravel's `APP_KEY`. Running `php artisan key:generate` does not affect backups.

## How encryption works

All encryption goes through `app/Services/EncryptionService.php`.

| Property | Value |
|---|---|
| Cipher | AES-256-CBC, through PHP's OpenSSL extension |
| Key | 32 bytes, the same for every file |
| IV | 16 random bytes, new for every file |
| Padding | PKCS#7 |
| Segment size | 1 MiB (1,048,576 bytes) of original data |
| Integrity check | None (see [Security notes](#security-notes)) |

The IV (initialization vector) makes identical files encrypt differently. It is not secret.

### Encrypted file layout

```
┌──────────┬──────────────────────┬──────────────────────┬─────┐
│ IV       │ segment 1            │ segment 2            │ ... │
│ 16 bytes │ 1 MiB + 16 bytes     │ 1 MiB + 16 bytes     │     │
└──────────┴──────────────────────┴──────────────────────┴─────┘
```

**Encrypting**

1. Generate a random IV and write it as the first 16 bytes.
2. Read 1 MiB of the original file, encrypt it as its own padded segment and write it.
3. Use the last 16 bytes of that segment as the IV for the next one.
4. Repeat to the end of the file. The last segment is usually shorter.

**Decrypting**

1. Take the IV from the first 16 bytes, or from the manifest or database.
2. Read 1 MiB + 16 bytes, decrypt it and write the result.
3. Use the last 16 bytes of the encrypted segment as the next IV.
4. Repeat to the end of the file.

Because every segment has its own padding, a file over 1 MiB **cannot** be decrypted in a single standard AES-CBC call. It has to be split at the segment boundaries. Changing the segment size in the code would make existing backups over 1 MiB unreadable.

### Encrypted size

Encrypted files are slightly larger than the originals:

- 16 bytes for the IV
- plus 1,048,592 bytes for each full 1 MiB
- plus any remainder, rounded up to the next multiple of 16 (a remainder that is already a multiple of 16 gains a full 16 bytes)

| Original | Encrypted |
|---:|---:|
| 0 | 16 |
| 15 | 32 |
| 16 | 48 |
| 15,799 | 15,824 |
| 1,048,576 | 1,048,608 |
| 3,000,000 | 3,000,064 |

### Where the IV is stored

The same IV is kept in three places:

1. The first 16 bytes of the encrypted file
2. `encryption_iv` in the ZIP's `manifest.json` (base64)
3. `gdrive_uploads.encryption_iv` in the database (base64)

The copy in the file is enough by itself, so **the key and the `.enc` file are all you need to recover the contents**.

## Encrypting: `backup:zip`

```bash
php artisan backup:zip [--limit=50000] [--max-batches=1] [--already-encrypted]
```

| Option | Default | Meaning |
|---|---|---|
| `--limit` | `50000` | Maximum files in one ZIP |
| `--max-batches` | `1` | Number of ZIPs to create. `0` continues until nothing is pending. |
| `--already-encrypted` | off | Zip existing `.enc` files without encrypting again, then delete those loose `.enc` files |

### Before you run it

Files must be queued in the `gdrive_uploads` table, which `php artisan gdrive:seed` fills from completed downloads. A file is pending when `is_uploaded` is false and `attempts` is below 3.

### What it does

1. Finds the first pending file and takes its folder, starting from `uploads/` (for example `uploads/sticker/thumb`).
2. Collects up to `--limit` pending files from that exact folder. Subfolders get their own ZIPs.
3. Encrypts each file into a temporary folder beside the ZIP.
4. Adds the `.enc` files and a `manifest.json` to the ZIP.
5. Sets `is_uploaded = true` on those records.
6. Deletes the temporary folder.

Your original files are not changed or deleted.

`is_uploaded = true` here only means "added to a ZIP". **The command does not upload anything**, so you still need to copy the ZIP to its destination.

### Output

```
<ZIP_OUTPUT_PATH>/
└── uploads/
    ├── category_cover/
    │   └── 0001.zip
    └── sticker/
        ├── 0001.zip
        └── thumb/
            └── 0001.zip
```

Every folder starts at `0001.zip`, so the name alone doesn't say where a ZIP came from. Keep the folder structure when you move ZIPs. If you have lost track, check `folder` in the manifest:

```bash
unzip -p 0001.zip manifest.json | head -5
```

### Manifest

```json
{
  "folder": "uploads/sticker/thumb",
  "batch_number": 1,
  "created_at": "2026-03-15T05:22:28+00:00",
  "files": [
    {
      "id": 101,
      "filename": "example.png",
      "zip_entry": "example.png.enc",
      "original_path": "F:\\Sticker_Backups/uploads/sticker/thumb/example.png",
      "encryption_iv": "<base64>",
      "original_size": 15799,
      "encrypted_size": 15824
    }
  ],
  "total_files": 1
}
```

The manifest is not encrypted, so anyone with the ZIP can read the file names, paths and sizes.

`total_files` can be higher than the number of files in the ZIP. This happens when several database records point to the same file: each gets a manifest entry, but the ZIP holds one copy. ZIPs made by earlier versions may also lack some fields, such as `original_path`.

## Decrypting: `backup:decrypt`

```bash
php artisan backup:decrypt "<zip>" [--output="<folder>"]
```

Without `--output`, files go into `<zip name>_decrypted` beside the ZIP. This command doesn't use the database, so it works on any machine that has the project and the right key.

### What it does

1. Extracts the whole ZIP into the output folder.
2. Reads `manifest.json` for the original names and IVs. If there is no manifest, it removes `.enc` from each name and takes the IV from the file.
3. Decrypts each `.enc` file, deleting it once it succeeds.
4. Deletes the extracted `manifest.json`.

The ZIP itself is not changed.

### Before you run it

- **Use an empty output folder if you can.** Files with the same names are overwritten without asking. Any `.enc` files already in the folder are decrypted and deleted too, and an existing `manifest.json` is lost.
- **Allow enough disk space**: about the size of the extracted ZIP, plus its largest file.
- **Check `folder` in the manifest** if the ZIP has been renamed or moved.

### Example: restoring into the sticker site

```bash
php -d extension=zip artisan backup:decrypt "E:/backups/uploads/sticker/thumb/0001.zip" --output="E:/laragon/www/sticker/public/uploads/sticker/thumb"
```

Keep the ZIP outside `public`, where it could be downloaded from the site.

### Checking the result

**Read the output, not just the exit code.** The command exits with `0` and prints a green success line even if some files failed. A good run has:

- no `Failed to decrypt` lines
- no `.enc` files left in the output folder
- a success count equal to the number of `.enc` files in the ZIP
- files that open normally

If files fail, fix the cause and run the command again from the original ZIP into a new folder. Failed files leave behind an empty or partial file under the original name, which is easy to mistake for a good one.

## Google Drive: one file at a time

These commands store each encrypted file separately on Drive instead of in a ZIP. They need a Google sign-in first, at `/google/auth`.

### `gdrive:upload`

Encrypts pending files to `storage/app/encrypted/<md5>.enc`, then uploads them under their original relative path with `.enc` added.

| Option | Meaning |
|---|---|
| `--limit=N` | Process at most N files, counted separately for encrypting and uploading |
| `--cleanup` | Delete local `.enc` files for all uploaded records afterwards |
| `--skip-encryption` | **Upload the original, unencrypted files** |
| `--encrypt-only`, `--upload-only` | Listed, but they do nothing (see [Known problems](#known-problems)) |

It uses MySQL/MariaDB's `GET_LOCK`, so it won't run on the default SQLite database.

`php artisan gdrive:cleanup` deletes leftover local `.enc` files. Try `--dry-run` first.

### `gdrive:download`

Downloads each file, decrypts it using the IV in the database and saves it in `BACKUP_DOWNLOAD_PATH` with the same folder structure.

| Option | Meaning |
|---|---|
| `--limit=N` | Download at most N files |
| `--file-id=ID` | Download one file by Google Drive ID |
| `--media-id=ID` | Download one file by `media_download_id` |
| `--skip-decryption` | Save the encrypted `.enc` file |
| `--output-path=PATH` | Save somewhere other than `BACKUP_DOWNLOAD_PATH` |

Files that already exist locally are skipped. Errors are written to `storage/logs/laravel.log`; the terminal only shows a count.

This command can't restore files that were backed up with `backup:zip`. Use `backup:decrypt` for those.

### Browser

`/gdrive/browse` lists uploaded files, with links to download each one decrypted (`/gdrive/download/{id}`) or encrypted (`/gdrive/download-encrypted/{id}`).

## Recovering files without this project

You only need the key and the ZIP.

### PHP script

Save this as `recover.php`. It uses the IV inside each file, so it doesn't need the manifest, Laravel or a database.

```php
<?php
// usage: php -d extension=zip recover.php <base64 key> <zip> <output dir>
[, $keyB64, $zipPath, $out] = $argv;
$key = base64_decode($keyB64, true);
if ($key === false || strlen($key) !== 32) exit("Key must be 32 bytes, base64 encoded\n");
if (!is_dir($out)) mkdir($out, 0755, true);

$zip = new ZipArchive();
if ($zip->open($zipPath) !== true) exit("Cannot open $zipPath\n");

const SEGMENT = 1048576 + 16; // 1 MiB of plaintext + 16 bytes of padding
$ok = $failed = 0;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $entry = $zip->getNameIndex($i);
    if (!str_ends_with($entry, '.enc')) continue;
    $data = $zip->getFromIndex($i);
    $iv = substr($data, 0, 16);
    $plain = '';
    for ($pos = 16; $pos < strlen($data); $pos += SEGMENT) {
        $segment = substr($data, $pos, SEGMENT);
        $part = openssl_decrypt($segment, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($part === false) { echo "FAILED $entry\n"; $failed++; continue 2; }
        $plain .= $part;
        $iv = substr($segment, -16);
    }
    file_put_contents($out . '/' . basename($entry, '.enc'), $plain);
    $ok++;
}
echo "Decrypted $ok, failed $failed\n";
```

```bash
php -d extension=zip recover.php "<ENCRYPTION_KEY>" 0001.zip recovered
```

### OpenSSL command line

This works for a single extracted file **whose original was 1 MiB or smaller**. Run it in Bash:

```bash
KEY_HEX=$(echo "<ENCRYPTION_KEY>" | base64 -d | xxd -p -c 64)
IV_HEX=$(head -c 16 image.png.enc | xxd -p)
tail -c +17 image.png.enc | openssl enc -d -aes-256-cbc -K "$KEY_HEX" -iv "$IV_HEX" > image.png
```

## Security notes

- **Anyone with the key can read every backup.** Never commit it, and don't store it next to the ZIPs.
- **The browser download routes have no login.** Anyone who can reach this app can open `/gdrive/download/{id}` and get decrypted files. Run it locally only, or add authentication first.
- **Changes to encrypted files may go unnoticed.** AES-CBC hides the contents but doesn't prove they are intact. A damaged or altered file can decrypt without an error and give corrupt output. To detect this, record a checksum when you create each ZIP (`sha256sum 0001.zip`) and compare it before restoring.
- **A wrong key doesn't always cause an error.** About 1 in 256 small files will "succeed" and produce garbage. If most files fail, treat the few successes as bad too.
- **File names are not hidden**, either in the ZIP listing or in the manifest.
- **Temporary files are deleted normally**, not securely wiped. Those from `backup:zip` are encrypted.

## Known problems

These are current behaviours in the code to work around until they are fixed.

| Problem | What to do |
|---|---|
| **`backup:zip` can overwrite an existing ZIP.** The next number is the count of ZIPs in the folder plus one. If `0001.zip` was moved away and `0002.zip` remains, the next batch replaces `0002.zip`. | Keep all ZIPs in the output folder, or move all of them out together. If you move them all, numbering restarts at `0001`, so don't merge the new ones over the old ones. |
| **`backup:decrypt` reports success when files fail** and exits with `0`. | Look for `Failed to decrypt` in the output. |
| **`gdrive:download` won't retry a file that failed to decrypt.** The failure leaves an empty or partial file, and the next run skips it because it exists. | Delete the bad file, then run it again. |
| **`--encrypt-only` and `--upload-only` are ignored** by `gdrive:upload`, which always does both steps. | Don't use `--encrypt-only` to avoid uploading. It will still upload. |
| **`gdrive:upload` can miss files in one run**, because records leave the pending list while it is being paged through. | Run it again until nothing is left to encrypt or upload. |
| **Drive can hold a different version from the one the database describes.** If a file with the same name is already on Drive, the upload is skipped, but the database keeps the IV of the new local copy. Decrypting then damages the first 16 bytes, often without an error. | Download with `--skip-decryption` and decrypt using the IV inside the file. |
| **Files uploaded with `--skip-encryption` fail in `gdrive:download`**, which tries to decrypt them. | Download them with `--skip-decryption`. |

## Troubleshooting

| Message or symptom | Likely cause | Fix |
|---|---|---|
| `Class "ZipArchive" not found` | The PHP `zip` extension is off | Add `-d extension=zip` after `php`, or enable it in `php.ini` |
| `ENCRYPTION_KEY must be a 32-byte base64 encoded key` | The key is missing, shortened or not base64 | Check `.env`. If the key looks right, run `php artisan config:clear`: the key is read with `env()`, which can't see `.env` while the config is cached. |
| `Decryption failed` on almost every file | Wrong key | Use the key that was in place when the ZIP was made |
| `Decryption failed` on a few files | Damaged files | Copy the ZIP again from its source and check it with `unzip -t` |
| `Failed to open ZIP file` | Incomplete or damaged ZIP | Copy or download it again |
| `No manifest.json found in the ZIP` | The manifest was removed, or the ZIP wasn't made by `backup:zip` | Usually harmless: the names and IVs come from the files themselves |
| Files decrypt but won't open | Wrong key, a damaged file or an IV mismatch | Try `recover.php` on a fresh copy of the ZIP |
| Files from the wrong folder appear | The ZIP was renamed or copied to the wrong place | Check `folder` in the manifest |
| `backup:zip` says everything is processed, but files are missing | They failed 3 times or were never queued | Check `attempts` and `last_error` in `gdrive_uploads`, fix the cause, then set `attempts` to 0 |
