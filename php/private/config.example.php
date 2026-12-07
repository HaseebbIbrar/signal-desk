<?php
// Signal Desk (PHP): copy this file to config.php in the SAME folder and fill it in.
// config.php holds secrets: keep it in the private folder (outside the web root, or in _private/
// behind "Require all denied"). Never commit it, never put it in a zip, never paste it in chat.
// Environment variables with the same names override these values.
return [
    // production = writes to the master workbook (GRAPH_MASTER_ITEM_ID)
    // development = writes to the COPY (GRAPH_DEV_ITEM_ID); refuses to start if it equals the master
    'APP_ENV' => 'development',

    // graph = live Microsoft Graph; mock = fake in-memory data (refused when APP_ENV=production)
    'WORKBOOK_BACKEND' => 'mock',

    // Exact public URL of the app, for the Origin (CSRF) check. Required in production.
    'APP_ORIGIN' => 'https://signals.swooscale.com',

    // Used for "Date Verified" (today) on the Decision Makers tab.
    'TIMEZONE' => 'Europe/Brussels',

    // Entra ID app registration "Signal Desk" (client credentials, Sites.Selected).
    'AZURE_TENANT_ID' => '',
    'AZURE_CLIENT_ID' => '',
    'AZURE_CLIENT_SECRET' => '',   // the NEW, rotated secret; never the one pasted in chat

    // From `npm run find-ids` (see the main README).
    'GRAPH_DRIVE_ID' => '',
    'GRAPH_MASTER_ITEM_ID' => '',
    'GRAPH_DEV_ITEM_ID' => '',

    // ";"-separated entries of  email|Display Name|base64(bcrypt hash)
    // Create one with:  php bin/hash-password.php
    'AUTH_USERS' => '',

    // Optional: where storage lives. Default: storage/ next to this file.
    'STORAGE_DIR' => '',

    // Candidate Desk (Atlas, read-only). Create the key in Atlas: Settings -> Integrations -> API Keys.
    // The key "acts as its user": it sees that user's lists plus company-wide/public lists.
    // ATLAS_BACKEND: '' = on when ATLAS_API_KEY is set; 'mock' = fake candidates (refused in production); 'off'.
    'ATLAS_BACKEND' => '',
    'ATLAS_API_KEY' => '',
    'ATLAS_BASE_URL' => 'https://api.recruitwithatlas.com',
    'ATLAS_PROFILE_URL' => 'https://my.recruitwithatlas.com/people-v2?profile={id}',
    // Calls panel -> Atlas kill switch. 'off' (default): Atlas stays read-only. 'on': saving a call also adds a person note
    // (when you wrote a note) and a task (when you picked a call-back date) in Atlas - nothing else is ever written there.
    // The API key then needs read-write scope (Atlas: Settings -> Developers -> API keys).
    'ATLAS_WRITES' => 'off',

    // Optional AI scoring for JD matching (Anthropic API). OFF by default: JD matching is rule-based and free.
    // To switch it on later: 'anthropic' plus a key from console.anthropic.com. 'mock' = fake AI (refused in production).
    // ANTHROPIC_MONTHLY_LIMIT_EUR: AI calls stop for the month once this is spent (default 50).
    'ANTHROPIC_BACKEND' => 'off',
    'ANTHROPIC_API_KEY' => '',
    'ANTHROPIC_MODEL' => 'claude-opus-5-5',
    'ANTHROPIC_MONTHLY_LIMIT_EUR' => '50',
    'ANTHROPIC_USD_TO_EUR' => '0.92',

    // "In the market" (Prospeo people search). Key: app.prospeo.io -> API. Searches cost 1 credit per page of 25,
    // revealing an email 1 credit, a mobile 10. PROSPEO_DAILY_CREDIT_CAP: credits the whole app may spend per day.
    // PROSPEO_BACKEND: '' = on when PROSPEO_API_KEY is set; 'mock' = fake people (refused in production); 'off'.
    'PROSPEO_BACKEND' => '',
    'PROSPEO_API_KEY' => '',
    'PROSPEO_DAILY_CREDIT_CAP' => '200',

    // lemlist (Outreach and Calls tabs). Key: lemlist -> Settings -> Integrations -> Generate a new API key.
    // LEMLIST_BACKEND: '' = on when LEMLIST_API_KEY is set; 'mock' = fake data (refused in production); 'off'.
    // LEMLIST_WEBHOOK_SECRET: a long random string (32+ characters) you make up; register it once with bin/lemlist-webhook.php --register.
    // LEMLIST_SHARED_SENDER: the lemlist user every allowed Signal Desk user sends/logs calls as (usr_…).
    // LEMLIST_SENDER_ALLOWED: comma-separated Signal Desk login emails allowed to send; everyone else can only view.
    // LEMLIST_USER_MAP: later, for separate lemlist users: {"login@email": {"userId": "usr_…", "email": "…", "mailboxId": "usm_…"}}
    // LEMLIST_ATTRIBUTION: first_positive (credit the channel of the first positive response) or all_touches.
    'LEMLIST_BACKEND' => '',
    'LEMLIST_API_KEY' => '',
    'LEMLIST_WEBHOOK_SECRET' => '',
    'LEMLIST_SHARED_SENDER' => 'usr_ppJJtGkzzXRXK7sxi',
    'LEMLIST_SENDER_ALLOWED' => '',
    'LEMLIST_USER_MAP' => '',
    'LEMLIST_ATTRIBUTION' => 'first_positive',
    // Outreach shows RUNNING campaigns only. 'true' also shows stopped ones (their history is kept for 12 months either way).
    'LEMLIST_SHOW_STOPPED' => 'false',
    // Calls tab kill switch. 'off' (default) = preview mode: every action is checked and shown, but NOTHING is sent to lemlist.
    // Switch to 'on' after testing: calls are logged, tasks completed/skipped, replies sent and labels set in lemlist.
    'LEMLIST_WRITES' => 'off',

    // Candidate Sourcing (Sourcing tab). Needs ANTHROPIC_BACKEND = 'anthropic' (it reads job ads and scores profiles) and Prospeo.
    // Nothing ever contacts a candidate.
    // SOURCING_WRITES: 'off' (default) = "Approve → Atlas" only shows what it would do. 'on' (together with ATLAS_WRITES = 'on'):
    //   Prospeo reveals email + mobile (about 11 credits), the person is found or created in Atlas, added to the Atlas job
    //   (first stage) and gets a note. No edits, deletes or stage moves, ever.
    // SOURCING_SHAREPOINT: 'on' = save each search's Excel file in SharePoint (same app credentials as the workbook; the Signal Desk
    //   app needs the Sites.Selected "write" role on the site). 'off' = the Excel file is a download button only.
    // SOURCING_DRIVE_ID: the document library to save in ('' = GRAPH_DRIVE_ID). SOURCING_FOLDER: the folder ('' = Searches).
    // SOURCING_MAX_CLAUDE_EUR / SOURCING_MAX_PROSPEO_CREDITS: default limits per search (also editable on Sourcing → Settings).
    'SOURCING_WRITES' => 'off',
    'SOURCING_SHAREPOINT' => 'off',
    'SOURCING_DRIVE_ID' => '',
    'SOURCING_FOLDER' => 'Searches',
    'SOURCING_MAX_CLAUDE_EUR' => '1',
    'SOURCING_MAX_PROSPEO_CREDITS' => '8',

    // LinkedIn task (Candidate Sourcing → LinkedIn research): the Claude Code routine that researches waiting searches in Chrome.
    // "Start search" starts it (weekdays 09:00-18:00 Brussels, one run at a time); otherwise its own hourly schedule picks searches up.
    // Set both with the helper on your own computer:  php bin/set-linkedin-task.php  (it writes them here; nothing is printed).
    // Never paste the token in chat, code or logs. Empty = the task is never started by Signal Desk.
    'LINKEDIN_TASK_ID' => '',
    'LINKEDIN_TASK_TOKEN' => '',
];
