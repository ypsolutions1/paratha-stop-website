# Paratha Stop website

The website for [parathastop.co.uk](https://www.parathastop.co.uk).

Everything that goes on the web server lives in the `public` folder:

- `index.html` – the whole site (Home, Our story, Franchise, Locations, Privacy policy, Terms & conditions)
- `images/` – logo, food photo, franchise artwork, maps and flags
- `.htaccess` – redirects the old WordPress page addresses to the new sections (Apache hosting)

## Deploying

One workflow, **Upload to staging or live** (`.github/workflows/deploy.yml`), set up the same way as the other YP Solutions sites.

- Every push to `main` uploads to **staging**.
- **Actions → Upload to staging or live → Run workflow** lets you pick `staging` or `live`, and tick **dry run** to only report what is on the server without uploading.
- A live upload backs up any files it would overwrite on the first upload to `site-backup-before-rebuild/`.

### Settings (Settings → Secrets and variables → Actions)

| Name | Type | Notes |
|---|---|---|
| `DEPLOY_METHOD` | Variable | `cpanel` to upload through the cPanel API; anything else uses FTP |
| `CPANEL_USERNAME` | Secret | cPanel account username |
| `CPANEL_API_TOKEN` | Secret | cPanel → Security → Manage API Tokens |
| `FTP_SERVER` | Secret | Also used as the cPanel host unless `CPANEL_HOST` is set |
| `CPANEL_DEPLOY_DIR` | Variable | Staging folder, relative to the cPanel home |
| `CPANEL_LIVE_DIR` | Variable | Live folder; defaults to `public_html` |
| `FTP_USERNAME`, `FTP_PASSWORD` | Secret | Only for FTP uploads |
| `FTP_SERVER_DIR` | Variable | Only for FTP uploads, ends with `/` |

The cPanel upload only sends files that changed, tracked in `.deploy-manifest.json` on the server.

## Franchise enquiry form

`public/submission.php` sends franchise enquiries with PHPMailer and checks them with reCAPTCHA v3. Its passwords are not in this repo: they live in `paratha-stop-config.php`, which must be uploaded to the cPanel **home folder** (the folder containing `public_html`), never inside the website folder. `submission.php` looks for it in each folder above itself, so one copy serves live and staging.

Use `config/paratha-stop-config.example.php` as the template. Add the staging hostname to `allowed_hostnames` if you want to test the form on staging.

## Before the first live upload

The live server currently runs WordPress. Most hosting serves `index.php` before `index.html`, so WordPress will keep showing until it is removed. Back up the WordPress site and remove it from the live folder first. The new `.htaccess` replaces the WordPress one.
