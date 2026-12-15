# Sticker Backup SSD

This project handles the encrypted backup of files into ZIP archives and provides tools for decrypting and extracting those archives.

For the file format, key setup, recovery without this project and troubleshooting, see [Encryption and Decryption](docs/ENCRYPTION.md).

## 🔐 Zip Creation with Encryption Process

The ZIP creation process reads pending files from the database, encrypts them, bundles them into ZIP archives based on their relative folders, and generates a manifest file for decryption.

### Command

```bash
php artisan backup:zip [options]
```

### Process Overview:

1. **Query Pending Files:** Finds files in the `GdriveUpload` table that haven't been uploaded yet and haven't failed multiple times.
2. **Batch Processing:** Groups files by their relative directory structure.
3. **Encryption:** Each file is individually encrypted using the `EncryptionService` and appended with an `.enc` extension in a temporary directory.
4. **Archiving:** The encrypted files, along with a generated `manifest.json` (containing original filenames, paths, IVs, and file sizes), are added to a ZIP file.
5. **Database Update & Cleanup:** Successfully zipped files are marked as `is_uploaded = true` in the database, and temporary encryption files are deleted.

### Parameters:

- `--limit` : **Number of files per ZIP.** Specifies the maximum number of files to include in a single ZIP batch (Default: `50000`).
- `--max-batches` : **Maximum number of batches to run.** Set to `0` for unlimited continuous processing until all files are zipped (Default: `1`).
- `--already-encrypted` : **Zip already encrypted files.** Skips the encryption step and directly zips files that have already been encrypted on disk.

---

## 🔓 Unzip Process with Decryption

The decryption process takes an encrypted ZIP archive, extracts its contents, reads the manifest for encryption initialization vectors (IVs) and original filenames, and restores the files to their original state.

### Command

```bash
php artisan backup:decrypt {zip_path} [options]
```

### Process Overview:

1. **Extraction:** The provided ZIP file is extracted into the specified output directory (or a dynamically generated folder next to the ZIP).
2. **Manifest Reading:** Reads the `manifest.json` to map the `.enc` files to their original names and retrieve their specific encryption IVs.
3. **Decryption:** Iterates through all `.enc` files, decrypting them back to their original state using the `EncryptionService`.
4. **Cleanup:** Deletes the extracted `.enc` files and the `manifest.json` file, leaving only the restored original files in the output directory.

### Parameters:

- `zip_path` : **(Required) Path to the ZIP file.** The absolute or relative path to the `.zip` archive you want to decrypt.
- `--output` : **Optional custom output directory.** The path where the decrypted files should be extracted and saved. If omitted, a folder named `{zip_filename}_decrypted` will be created in the same directory as the ZIP file.

---
