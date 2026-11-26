# LabInstaller

**Software management for the computer labs of a Portuguese polytechnic school** —
183 Windows PCs in 12 labs, in daily use by the IT staff since 2025.

LabInstaller replaces "walk to every PC with a USB stick" with a web panel. The IT team
sees every PC's hardware, installed software, install status and usage, connects to it
remotely, and pushes software to a whole lab in a few clicks. An agent on every PC installs
what its lab needs and repairs failed installs by itself, escalating up to a clean reinstall
before it alerts anyone. Students get a desktop app to install licensed software on their
own laptops after signing in with their university Active Directory account.

> This repository is a **portfolio**: screenshots, the architecture and a selection of real
> code from the project. The full source stays private because it describes the school's
> internal infrastructure. The interface is in Portuguese; the screenshots below were taken
> with the text translated to English, and IP/MAC addresses and student names are fictitious.

![Dashboard](docs/screenshots/01-dashboard.png)

## What it does

| | |
|---|---|
| **Labs at a glance** | Every lab shows how many PCs are on, ready, still installing or need attention. Each number is a filter. |
| **Push software** | Associate a package (and version) with a lab; every PC installs it at the next logon, or right away with *Install now* on the PCs that are on. Live progress per PC. |
| **Self-healing agent** | A PowerShell agent on every PC classifies install errors (MSI busy, corrupt download, full disk, broken feed credentials…), fixes them and retries. The server escalates each failing PC `normal → force → purge` and only alerts a human when that is exhausted. |
| **Remote access** | Remote desktop, PowerShell/cmd terminal, Wake-on-LAN, shutdown/restart and PowerShell commands on a whole lab, all through MeshCentral, inside the panel. |
| **PC details** | Hardware, installed software, domain trust status, MeshCentral status and full history for each PC. |
| **Usage** | The agent runs at every logon, so each run is a login: logins per day, per lab, unused PCs, Excel export. |
| **Packages** | Create a Chocolatey package from an `.exe/.msi` (installer type and silent arguments are detected), publish it to the private ProGet feed, promote it between feeds, test it on one PC. |
| **Student installer** | A WinForms app: students sign in with their AD account, pick a program and it installs. Rate limits, per-user daily limits and a block list are set from the panel. |
| **Alerts** | Bell in the panel + e-mail digest: PCs that left the domain, failed installs that need a human, missing MeshCentral agent, full disks. |

## Architecture

```mermaid
flowchart LR
    subgraph Server["Windows server"]
        P["Admin panel<br/>PHP + vanilla JS<br/>SQLite"]
        F["feed.php<br/>authenticating proxy"]
        G[("ProGet<br/>private NuGet feed")]
        M["MeshCentral"]
    end
    A["Agent on every lab PC<br/>PowerShell + Chocolatey"] -- "status, inventory, logins" --> P
    P -- "apps + strategy per PC" --> A
    A -- "packages" --> G
    S["Student installer<br/>PowerShell WinForms"] -- "AD sign-in → session token" --> P
    S -- "packages, with the session token" --> F
    F -- "real API key (never leaves the server)" --> G
    P -- "remote desktop, terminal,<br/>Wake-on-LAN, commands" --> M
    M --- A
    AD[("Active Directory")] --- P
```

## Screenshots

| | |
|---|---|
| ![Lab PCs](docs/screenshots/02-lab-pcs.png) **PCs of a lab** — install progress, last contact, actions per PC | ![PC panel](docs/screenshots/03-pc-panel.png) **PC side panel** — install, MeshCentral and domain status |
| ![Terminal](docs/screenshots/04-terminal.png) **Remote PowerShell** on a lab PC, inside the panel (xterm.js over the MeshCentral relay) | ![Command](docs/screenshots/05-command.png) **PowerShell command** on a whole lab, with the result of each PC |
| ![Install now](docs/screenshots/06-install-now.png) **Install now** on the PCs that are on | ![Usage](docs/screenshots/07-usage.png) **Usage** — logins per day and per lab |
| ![New package](docs/screenshots/08-new-package.png) **New package** from an installer or a script | ![Student installer settings](docs/screenshots/09-student-installer.png) **Student installer** — limits and installs |

**Student installer app** (PowerShell + WinForms): welcome, AD sign-in, choose a program, done.

![Student installer app](docs/screenshots/10-student-app.png)

## Code samples

Real files (or excerpts) from the project, unchanged — the comments are in Portuguese, as in
the original code.

| File | What it shows |
|---|---|
| [`samples/agent/self-healing-install.ps1`](samples/agent/self-healing-install.ps1) | The agent's install loop: runs Chocolatey with a timeout, classifies the error, applies the matching fix (wait for MSI, clear cache, free disk, repair Windows Installer, re-create the feed source…) and retries with back-off. |
| [`samples/server/escalation-ladder.php`](samples/server/escalation-ladder.php) | The server side of self-healing: every failure moves the PC one step up `normal → force → purge`; a person is alerted only after that. |
| [`samples/server/StudentSession.php`](samples/server/StudentSession.php) | Short-lived, IP-bound, revocable session tokens for the student installer (only the SHA-256 hash is stored), with a per-IP rate limit. The threat model is in the header comment. |
| [`samples/server/feed-proxy.php`](samples/server/feed-proxy.php) | NuGet proxy in front of ProGet: validates the session token, streams 1 GB packages without buffering, and rewrites feed URLs so Chocolatey never talks to ProGet directly. |
| [`samples/server/mesh-matching.php`](samples/server/mesh-matching.php) | Matching each PC to its MeshCentral device by MAC, then hostname, only inside lab groups. |
| [`samples/panel/remote-terminal.js`](samples/panel/remote-terminal.js) | The in-panel remote terminal: temporary MeshCentral share, xterm.js, resize, copy, full screen, and cleanup of the share when the window or tab closes. |

## Stack

- **Panel:** PHP 8, SQLite, vanilla JavaScript (no framework), CSS with light/dark theme
- **Agent and student installer:** PowerShell 5.1, WinForms, Chocolatey
- **Infrastructure:** ProGet (private NuGet feeds), MeshCentral (remote access), Active Directory, IIS/Apache on Windows Server

## How it was built

I designed the interface and the workflows together with the teachers and IT staff who use
it every day, and iterated on it with them. My strongest side is JavaScript/React; I wrote
the PHP back end with Claude Code as a pair programmer and I'm learning PHP properly as I go.
