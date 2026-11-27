# Our Storybook

A book that you never really finish writing.

A small private website for two. PHP on Vercel, with Supabase for login.

## Run it on your computer

1. Install PHP 8 (with the curl extension).
2. Fill in `.env` (see below).
3. In this folder run:

```
php -S localhost:8000 api/index.php
```

4. Open http://localhost:8000

## Setup

1. Create a new Supabase project.
2. Copy the Project URL and the anon public key into `.env`.
3. In Supabase, go to Authentication, then Users, then Add user. Create the two accounts and tick "Auto Confirm User".
4. In the Authentication sign-in settings, turn OFF "Allow new users to sign up" so nobody else can make an account.
5. Push this repo to GitHub (keep it **Private**).
6. Import it in Vercel and add `SUPABASE_URL` and `SUPABASE_ANON_KEY` under Settings, then Environment Variables.

## Folders

- `api/index.php`: the router (decides which page to show)
- `lib/`: helpers for the .env file and for login
- `pages/`: the pages (login, home)
- `assets/`: pictures

## Rules

- Never commit `.env`.
- Never put the Supabase service role key in this project.