-- The existing listed flag remains authoritative for directory access.
ALTER TABLE users ADD COLUMN public_stats INTEGER NOT NULL DEFAULT 1 CHECK(public_stats IN (0,1));
CREATE INDEX users_public_stats ON users(listed,blocked,public_stats,joined DESC,id DESC);

CREATE TABLE privacy_cases (
 id INTEGER PRIMARY KEY,
 user INTEGER NOT NULL REFERENCES users,
 kind TEXT NOT NULL CHECK(kind IN ('access','export','correction','deletion','restriction','objection','withdrawal','limit')),
 status TEXT NOT NULL DEFAULT 'open' CHECK(status IN ('open','review','completed','declined')),
 details TEXT NOT NULL DEFAULT '', notes TEXT NOT NULL DEFAULT '', response TEXT NOT NULL DEFAULT '',
 created INTEGER NOT NULL, updated INTEGER NOT NULL, due TEXT NOT NULL DEFAULT '', closed INTEGER,
 verified INTEGER NOT NULL DEFAULT 0 CHECK(verified IN (0,1)),
 verified_at INTEGER, verified_by INTEGER REFERENCES users, verified_version INTEGER,
 legal_hold INTEGER NOT NULL DEFAULT 0 CHECK(legal_hold IN (0,1)),
 revision INTEGER NOT NULL DEFAULT 1,
 CHECK((status IN ('completed','declined'))=(closed IS NOT NULL)),
 CHECK(verified=0 OR (verified_by IS NOT NULL AND verified_at IS NOT NULL AND verified_version IS NOT NULL)),
 CHECK(status<>'completed' OR verified=1)
);
CREATE INDEX privacy_user ON privacy_cases(user,created DESC,id DESC);
CREATE INDEX privacy_queue ON privacy_cases(status,due,created,id);
CREATE INDEX privacy_holds ON privacy_cases(user,legal_hold);
CREATE UNIQUE INDEX privacy_active_request ON privacy_cases(user,kind) WHERE status IN ('open','review');
CREATE TABLE privacy_case_holds (
 id INTEGER PRIMARY KEY, request INTEGER NOT NULL REFERENCES privacy_cases,
 actor INTEGER NOT NULL REFERENCES users, active INTEGER NOT NULL CHECK(active IN (0,1)),
 reason TEXT NOT NULL, created INTEGER NOT NULL
);
CREATE INDEX privacy_hold_history ON privacy_case_holds(request,id DESC);
