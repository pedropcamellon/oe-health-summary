# My Health Summary

A patient-facing SMART on FHIR app for OpenEMR. A patient opens it from the patient portal, or signs
in on the app's own page, and sees their record in one place:

- **Allergies** first, high-risk ones marked.
- **Health problems**, current and past.
- **Medicines:** prescriptions with dosage, prescriber and refills, plus medicines on their list.
- **Test results**, flagged high or low against the lab's normal range, with a trend line and the
  full history of each test, and lab reports with their conclusions.
- **Vital signs:** blood pressure, weight, heart rate and the rest, with trend lines and every reading.
- **Visits and clinical notes:** notes are shown as text, and other documents can be downloaded.
- **Immunizations, procedures, care team, goals and care plans, insurance, implanted devices,
  smoking status.**
- **Upcoming appointments.**
- **Print or save as PDF:** the whole record, including the detail pages.
- **Download** everything as a FHIR file the patient can keep or share.

It only reads. It never writes to the chart.

## Install in five minutes

You need PHP 8.1+ with curl on a web server with HTTPS, and an OpenEMR with the FHIR API and the
patient portal on. No database, no Composer, no build step, no configuration file to edit.

1. **Copy** this folder to your web server, for example as `/var/www/html/health-summary`.
   - The web server must be able to write to `var/`: `chown www-data var` on Debian/Ubuntu, or the
     Apache user on your system.
   - Apache reads the included `.htaccess` files, which keep everything outside `public/` private.
     On nginx, point the site's root at `public/`.
2. **Open** `https://your-server/health-summary/public/setup.php`.
3. **Claim it.** Enter the setup key from `var/setup-key.txt`, so nobody else can claim a fresh
   install, and choose an administrator password.
4. **Connect OpenEMR.** Type your OpenEMR address, such as `https://ehr.example.org`. The app finds
   OpenEMR's FHIR API, registers itself, and asks only for what your OpenEMR offers.
5. **Enable it in OpenEMR** under **Admin → System → API Clients** ("My Health Summary"). Then press
   **Check** on the setup page; it confirms OpenEMR has enabled it.

Patients can now:
- open it from **Health Apps** in the patient portal, on an OpenEMR with the portal SMART launcher
  ([openemr/openemr#15272](https://github.com/openemr/openemr/pull/15272));
- or sign in on the app's own page, `…/public/index.php`, with their portal account. This works on
  any OpenEMR with SMART on FHIR.

### When OpenEMR launches from a different address

OpenEMR launches apps from its **Site Address** (Admin → Config → Connectors), which may not be the
address you connected with. If a patient tries to open the app from such an address, the app turns
them away, so a forged address can never receive a sign-in code. It then shows the address on the
setup page with an **Add it to this server** button. One click, and launches from there work too.
You can also add addresses yourself under **Other addresses OpenEMR launches from**.

### Settings

On the setup page:

- **App address:** detected on first run. Change it if the app sits behind a proxy, then press
  **Register again**.
- **Check OpenEMR's TLS certificate:** on by default. Turn it off only for a test OpenEMR with a
  self-signed certificate.
- **Administrator password.**

Everything is kept in `var/config.json`, which is git-ignored and never web-accessible. To start
over, delete `var/config.json`.

## Security

- **Confidential client:** `client_secret_post` with PKCE S256. The access token stays in the PHP
  session on the server, and the browser never sees it.
- **Issuer allowlist:** the app only launches against servers it is registered with, or addresses
  an administrator added. An unknown address is refused before any redirect.
- **Patient scopes only, read only:** `launch` for a portal launch, `launch/patient` for a sign-in
  on the app's page. OpenEMR binds a portal launch to the patient it was made for.
- **Documents:** fetched only from the patient's own OpenEMR. HTML and XML are reduced to text and
  never rendered. PDFs and other files are offered as downloads.
- **Page defaults:** a strict Content-Security-Policy with no inline script or style, CSRF tokens on
  every form, `Cache-Control: no-store`, HttpOnly SameSite cookies, and `Secure` cookies over HTTPS.
- **Setup:** claiming a fresh install needs the setup key from the server. The administrator
  password is stored hashed, and repeated wrong guesses are slowed down.

## How it works

| File | Role |
|---|---|
| `public/setup.php` | First-run claim, connecting servers, Check, addresses, settings. |
| `public/launch.php`, `public/callback.php` | SMART launch (portal or app sign-in) and the token exchange. |
| `public/index.php` | The summary, the sign-in page, and the print view (`?print=1`). |
| `public/section.php` | Lab results, vital signs, visits and notes, history. |
| `public/document.php`, `public/download.php` | One note or document; the FHIR download. |
| `src/Summary.php` | Reads 18 searches in parallel and turns each resource type into rows. |
| `src/Fhir.php`, `src/Http.php` | Parallel searches that follow next pages (up to 5 per search), and server-only Binary fetches. |
| `src/Smart.php`, `src/Setup.php`, `src/Config.php` | Discovery, registration and its check, PKCE, the token; setup; settings. |
| `src/Format.php`, `src/Sparkline.php` | Dates, values, ranges and lab flags; the SVG trend lines. |

The summary is cached in the session for five minutes. **Refresh** reads the record again.
A section that wasn't allowed, or that failed, says why while the rest still show.

## Test

```bash
php tests/unit.php
php tests/e2e.php
```

`tests/e2e.php` runs the whole app against `tests/mock-ehr.php`, a stand-in for OpenEMR's SMART and
FHIR endpoints. It covers:

- the setup wizard: the setup key, the password, connecting a server, Check before and after OpenEMR
  enables the client, and adding an address;
- a sign-in on the app's page and a portal launch;
- every page, with a paged search;
- documents, including one on another server, which is never fetched;
- the download, the print view, and sign-out.

## License

GNU General Public License v3. See [LICENSE](LICENSE).
