# KodeAura7 Client Project Tracker

Node.js + MySQL app for `track.kodeaura7.in`: the owner manages clients, projects and tasks; each client sees only their own projects. See `docs/ARCHITECTURE.md` and `docs/DEPLOY.md`.

## Run locally
```
npm install
cp .env.example .env        # fill in DB_*, SESSION_SECRET; set NODE_ENV=development and MAIL_MODE=log
# create the database, import sql/schema.sql, then:
node scripts/create-owner.js "Your Name" you@example.com 'a-long-password'
npm start                   # http://localhost:3000
```

## Tests
`KA7_ENV_FILE=tests/local.env npm test` runs `tests/e2e.test.js`. **It wipes the database named in that file**, so point it at a throwaway database only.

## Branches
`main` -> track.kodeaura7.in, `staging` -> track-staging.kodeaura7.in.

Note: the older documents in `docs/` (plan, test plan/report, owner and client guides) were written for the PHP version; screens and wording are unchanged, but technical details (PHP, config.php) no longer apply. `docs/DEPLOY.md` and `docs/ARCHITECTURE.md` are current.
