<?php

/*
 * No routes of our own: the whole web UI is the Filament panel at the site
 * root (app/Providers/Filament/AdminPanelProvider.php), with its own login.
 * Health (/up) is registered in bootstrap/app.php and the Telegram webhook by
 * Telegraph.
 */
