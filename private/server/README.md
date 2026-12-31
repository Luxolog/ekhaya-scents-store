# Private application code

This directory is copied outside Apache's public document root at `/opt/ekhaya/private/server`.

The V2 business logic, local configuration and secrets must live here or in Render environment variables. Never place secrets in `public/` or commit credentials.