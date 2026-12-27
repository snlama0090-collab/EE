# Diagrams — EV Charging Station Finder Project Report

All diagrams are authored in **Mermaid.js** (`.mmd`), plain-text files that render natively on GitHub and can be exported to PNG/SVG for insertion into the Word/PDF project report.

## Files

| # | File | Type | Purpose |
|---|------|------|---------|
| 1 | `01-system-architecture.mmd` | System Architecture | Full stack: browser → Apache/PHP → MySQL, plus external services (Google OAuth, eSewa, Nominatim, CDNs) |
| 2 | `02-mvc-architecture.mmd` | MVC Architecture | Model / View / Controller mapping to actual files in this repo |
| 3 | `03-dfd-level0.mmd` | DFD Level 0 | Context diagram: system + external entities and data flows |
| 4 | `04-dfd-level1.mmd` | DFD Level 1 | 7 processes + data stores |
| 5 | `05-dfd-level2.mmd` | DFD Level 2 | Decomposition of Process 4 (Booking & Charging Session) |
| 6 | `06-er-diagram.mmd` | ER Diagram | Core transactional tables with PK/FK relationships (subset — full schema in `database/schema.sql`) |
| 7 | `07-use-case.mmd` | Use Case Diagram | UML actors (Driver, Station Owner, Admin, eSewa Gateway) with «include»/«extend» relationships. Uses Mermaid v12+ `usecase-beta` syntax — may not render on GitHub if its bundled Mermaid is older; mermaid.live works |
| 8 | `08-iterative-development.drawio` | SDLC — Iterative Development | Six-stage iteration cycle (Requirements Analysis → Design → Implementation → Testing → Deployment → Review and Feedback) around an increment hub, with WattPulse's four real iterations listed. draw.io only — no `.mmd` counterpart |
| 9 | `09-system-flow.drawio` | System Flow | End-to-end driver journey as a flowchart: Sign In (with register/OTP loop) → search → select → availability decision → reserve + eSewa booking fee → start charging → stop-early / auto-complete branches → charger released. draw.io only — no `.mmd` counterpart |
| 10 | `10-physical-dfd.drawio` | Physical DFD (Level 1) | Implementation-specific companion to the logical DFDs (03–05): processes named after real modules (`api/auth/*.php`, `api/bookings.php`, `EsewaPayment.php`…), stores as real MySQL tables + `logs/app.log` file, external systems (Google OAuth, Gmail SMTP, eSewa API), and flows labeled with protocols (HTTP POST/JSON, SMTP, cURL, SQL/PDO, HMAC). Gane-Sarson notation. draw.io only — no `.mmd` counterpart |
| — | `06-er-diagram-classic.svg` / `.png` | ER exports | Classic entity-box render of #6 for the Word/PDF report (see note below) |
| — | `01-system-architecture.drawio` … `10-physical-dfd.drawio` | draw.io (one per diagram) | Editable draw.io version of each diagram — open at [app.diagrams.net](https://app.diagrams.net) (File → Open) or the desktop app. DFD files (03–05) use **Gane-Sarson notation** — shadowed external entities, numbered header-band processes (0, 1.0–5.0, 3.1–3.4), open-ended D-numbered data stores (D1–D6); file 10 is the **physical** DFD in the same notation. ER file uses **Chen notation**: entities (rectangles), attributes (ellipses — PK underlined), relationships (diamonds) with 1 / N / 0..1 cardinality labels. Use case file (07) is standard **UML** — stick-figure actors, oval use cases, system boundary, dashed «include»/«extend» arrows. SDLC file (08) is the iterative development cycle. System flow file (09) is a classic flowchart with terminators, processes, and decision diamonds. All on single A4 landscape pages (print or PDF-export lands on one sheet) |

> **Note on the ER diagram:** Mermaid **v11+** (GitHub, mermaid.live, current VS Code extensions) renders `erDiagram` in a **database-table style** by design — one row per attribute with key badges. The `.mmd` source above is valid on all versions; it is not an error. The `-classic` exports were rendered with `@mermaid-js/mermaid-cli@10.9.1` (the last line with the original entity-box ER renderer) for a conventional look in the printed report:
> ```bash
> npx -y @mermaid-js/mermaid-cli@10.9.1 -i docs/diagrams/06-er-diagram.mmd -o docs/diagrams/06-er-diagram-classic.png -s 2
> ```

## Exporting to Image (for Word/PDF)

**Option A — Mermaid Live Editor (no install):**
1. Open https://mermaid.live
2. Paste the contents of any `.mmd` file
3. Click the download icon → PNG or SVG

**Option B — Mermaid CLI (if Node is installed):**
```bash
npx @mermaid-js/mermaid-cli -i docs/diagrams/01-system-architecture.mmd -o docs/diagrams/01-system-architecture.png -s 2
```

**Option C — VS Code:**
Install the "Mermaid Markdown Editor" or "Mermaid Preview" extension to preview `.mmd` files directly.
