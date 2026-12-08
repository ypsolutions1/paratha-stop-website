# Paratha Stop website

The website for [parathastop.co.uk](https://www.parathastop.co.uk).

Everything that goes on the web server lives in the `public` folder:

- `index.html` – the whole site (Home, Our story, Franchise, Locations, Privacy policy, Terms & conditions)
- `images/` – logo, food photo, franchise artwork, maps and flags
- `.htaccess` – redirects the old WordPress page addresses to the new sections (Apache hosting)

## Deploying

There are two GitHub Actions workflows:

| Workflow | When it runs | Uploads to |
|---|---|---|
| **Deploy to staging** | Automatically on every push to `main` (or by hand) | Staging FTP space |
| **Deploy to production** | Only by hand, from the Actions tab | Live site |

Only changed files are uploaded. Files already on the server that are not in `public` are left alone; nothing is deleted.

### 1. Add the FTP details

In the repo go to **Settings → Secrets and variables → Actions → Secrets → New repository secret** and add:

| Secret | Example |
|---|---|
| `STAGING_FTP_SERVER` | `ftp.example.com` |
| `STAGING_FTP_USERNAME` | |
| `STAGING_FTP_PASSWORD` | |
| `STAGING_FTP_DIR` | `/staging.parathastop.co.uk/` |
| `PRODUCTION_FTP_SERVER` | `ftp.parathastop.co.uk` |
| `PRODUCTION_FTP_USERNAME` | |
| `PRODUCTION_FTP_PASSWORD` | |
| `PRODUCTION_FTP_DIR` | `/public_html/` |

The `_DIR` values are the folder the site should be uploaded into, relative to where the FTP login lands. They must end with `/`.

The upload uses **FTPS** (encrypted FTP) on port 21 by default. If the host only supports plain FTP, add a variable (the **Variables** tab, not Secrets) called `FTP_PROTOCOL` with the value `ftp`. To use a different port, add a variable `FTP_PORT`.

### 2. Deploy to staging

Push to `main`, or go to **Actions → Deploy to staging → Run workflow**. Check the staging site.

### 3. Deploy to production

Go to **Actions → Deploy to production → Run workflow**, type `production` in the confirm box and run it.

Optional extra safety: in **Settings → Environments → production**, add yourself as a required reviewer so every production deploy waits for your approval.

## Before the first production deploy

The live server currently runs WordPress. Most hosting serves `index.php` before `index.html`, so WordPress will keep showing until it is removed. Back up the WordPress site, remove it from the production folder, then run the production deploy. The new `.htaccess` replaces the WordPress one.
