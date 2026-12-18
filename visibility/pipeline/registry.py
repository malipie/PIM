import fcntl
import json
import sqlite3
import time
from contextlib import closing, contextmanager
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

from pipeline.files import digest

WARSAW = ZoneInfo("Europe/Warsaw")
STAGES = ("research", "brief", "material", "review", "illustration", "preview", "publishing", "verified", "reported")


@contextmanager
def lock(path, *, wait=False):
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a") as stream:
        try:
            fcntl.flock(stream, fcntl.LOCK_EX | (0 if wait else fcntl.LOCK_NB))
        except BlockingIOError:
            yield False
        else:
            yield True


class Registry:
    @classmethod
    def readonly(cls, path):
        registry = cls.__new__(cls)
        registry.db = sqlite3.connect(Path(path).resolve().as_uri() + "?mode=ro", uri=True)
        registry.db.row_factory = sqlite3.Row
        registry.db.execute("BEGIN")
        return registry

    def __init__(self, path):
        Path(path).parent.mkdir(parents=True, exist_ok=True)
        self.db = sqlite3.connect(path)
        self.db.row_factory = sqlite3.Row
        self.db.executescript("""
            PRAGMA journal_mode=WAL;
            PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS jobs (
              id TEXT PRIMARY KEY, topic TEXT NOT NULL, scope TEXT NOT NULL, kind TEXT NOT NULL,
              task TEXT NOT NULL, started TEXT NOT NULL, stage TEXT NOT NULL, payload TEXT NOT NULL,
              retries INTEGER NOT NULL DEFAULT 0, not_before REAL NOT NULL DEFAULT 0,
              last_attempt_day TEXT, reason TEXT, finished TEXT, asset INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS events (
              event_id INTEGER PRIMARY KEY, job_id TEXT NOT NULL, timestamp REAL NOT NULL,
              phase TEXT NOT NULL, detail TEXT NOT NULL
            );
            CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS costs (
              id TEXT PRIMARY KEY, month TEXT NOT NULL, provider TEXT NOT NULL,
              category TEXT NOT NULL, amount INTEGER NOT NULL CHECK(amount >= 0),
              reserved INTEGER NOT NULL DEFAULT 0 CHECK(reserved >= 0),
              status TEXT NOT NULL
            );
        """)

    def state(self, name):
        row = self.db.execute("SELECT value FROM settings WHERE key=?", (name,)).fetchone()
        return json.loads(row["value"]) if row else None

    def setting(self, name, value):
        with self.db:
            self.db.execute("INSERT OR REPLACE INTO settings VALUES (?,?)", (name, json.dumps(value)))

    def start(self, task, day, scope):
        job = digest(f"harmon:{scope}:{task['id']}".encode())[:24]
        with self.db:
            self.db.execute(
                """INSERT OR IGNORE INTO jobs(id,topic,scope,kind,task,started,stage,payload,asset)
                   VALUES (?,?,?,?,?,?,'research','{}',?)""",
                (job, task["id"], scope, task["kind"], json.dumps(task), day,
                 int(task["asset"] != "none")),
            )
        return self.get(job)

    def get(self, job):
        return dict(self.db.execute("SELECT * FROM jobs WHERE id=?", (job,)).fetchone())

    def update(self, job, stage, payload):
        current = self.get(job)
        allowed = {"failed", "skipped"} if current["stage"] not in ("verified", "reported") else set()
        if current["stage"] in STAGES[:-1]:
            allowed.add(STAGES[STAGES.index(current["stage"]) + 1])
        if stage not in allowed:
            raise ValueError(f"Niedozwolone przejście {current['stage']} → {stage}")
        finished = datetime.now(WARSAW).date().isoformat() if stage == "reported" else None
        with self.db:
            self.db.execute("""UPDATE jobs SET stage=?, payload=?, reason=NULL, not_before=0,
                            finished=COALESCE(?,finished) WHERE id=?""",
                            (stage, json.dumps(payload, ensure_ascii=False), finished, job))
            self.event(job, stage, {"keys": list(payload)})

    def event(self, job, phase, detail):
        self.db.execute("INSERT INTO events(job_id,timestamp,phase,detail) VALUES (?,?,?,?)",
                        (job, time.time(), phase, json.dumps(detail, ensure_ascii=False)))

    def checkpoint(self, job, stage, payload):
        with self.db:
            row = self.db.execute("UPDATE jobs SET payload=? WHERE id=? AND stage=?",
                                  (json.dumps(payload, ensure_ascii=False), job, stage))
            if row.rowcount != 1:
                raise ValueError("Zadanie nie jest na etapie zapisywanego punktu kontrolnego")

    def attempt(self, job, session, phase):
        with self.db:
            self.event(job, "openclaw_request", {"session": session, "phase": phase})

    def defer(self, job, reason, until, day, *, repair=False):
        with self.db:
            self.db.execute("""UPDATE jobs SET reason=?, not_before=?, retries=retries+?,
                            last_attempt_day=? WHERE id=?""",
                            (reason, until, int(repair), day, job))
            self.event(job, "deferred", {"reason": reason, "until": until, "repair": repair})

    def outstanding(self, scope):
        return self.db.execute("""SELECT * FROM jobs WHERE scope=? AND stage NOT IN ('failed','reported','skipped')
                               ORDER BY CASE stage WHEN 'publishing' THEN 0 ELSE 1 END, started, id LIMIT 1""",
                               (scope,)).fetchone()

    def used_topic(self, task, scope):
        return self.db.execute("""SELECT 1 FROM jobs WHERE topic=? AND (scope=? OR
                               json_extract(payload,'$.receipt.status')='published')""", (task, scope)).fetchone()

    def published_topic(self, task):
        return self.db.execute("""SELECT 1 FROM jobs WHERE topic=? AND stage='reported'
                               AND json_extract(payload,'$.receipt.status')='published'""", (task,)).fetchone()

    def recent(self, scope, field, start):
        clause = "asset=1" if field == "asset" else "kind=?"
        args = (scope, start) if field == "asset" else (scope, start, field)
        return self.db.execute(f"""SELECT count(*) FROM jobs WHERE
                                  (scope=? OR json_extract(payload,'$.receipt.status')='published')
                                  AND stage='reported' AND finished>=? AND {clause}""", args).fetchone()[0]

    def expense(self, key, month, provider, category, amount, policy, *, reserve_zero=False):
        if not isinstance(amount, int) or amount < 0:
            raise ValueError("Kwota powinna być nieujemną liczbą groszy")
        if category not in ("fixed", "deposit", "api", "experiment"):
            raise ValueError("Nieznany rodzaj kosztu")
        paid = category in ("api", "experiment")
        try:
            self.db.execute("BEGIN IMMEDIATE")
            prior = self.db.execute("SELECT * FROM costs WHERE id=?", (key,)).fetchone()
            if prior:
                if (prior["month"], prior["provider"], prior["category"], prior["amount"] + prior["reserved"]) != (
                    month, provider, category, amount
                ):
                    raise ValueError("Sprzeczny ponowny zapis kosztu")
                return
            total = self.total(month) + amount
            if total > policy["limitGrosz"]:
                raise ValueError("Miesięczny limit wydatków")
            if paid and (not policy["paidEnabled"] or provider not in policy["approvedProviders"]):
                raise ValueError("Brak zgody na płatne wywołania")
            threshold = policy["stopExperimentsGrosz"] if category == "experiment" else policy["stopPaidCallsGrosz"]
            if paid and total >= threshold:
                raise ValueError("Rezerwa budżetu")
            reservation = paid or (reserve_zero and amount == 0)
            self.db.execute("INSERT INTO costs VALUES (?,?,?,?,?,?,?)", (
                key, month, provider, category, 0 if reservation else amount,
                amount if reservation else 0, "reserved" if reservation else "settled",
            ))
            self.event(key, "cost_recorded", {"amountGrosz": amount, "reserved": reservation})
            self.db.commit()
        finally:
            if self.db.in_transaction:
                self.db.rollback()

    def settle(self, key, amount):
        with self.db:
            entry = self.db.execute("SELECT * FROM costs WHERE id=?", (key,)).fetchone()
            if not entry or not isinstance(amount, int) or amount < 0:
                raise ValueError("Nieprawidłowe rozliczenie")
            if entry["status"] == "settled":
                if entry["amount"] == amount:
                    return
                raise ValueError("Koszt jest już rozliczony")
            if amount > entry["reserved"]:
                self.db.execute("INSERT OR REPLACE INTO settings VALUES (?,?)",
                                ("budget_incident", json.dumps({"id": key, "amountGrosz": amount})))
            self.db.execute("UPDATE costs SET amount=?,reserved=0,status='settled' WHERE id=?",
                            (amount, key))
            self.event(key, "cost_settled", {"amountGrosz": amount})

    def total(self, month):
        return self.db.execute("SELECT COALESCE(sum(amount+reserved),0) FROM costs WHERE month=?",
                               (month,)).fetchone()[0]

    def backup(self, destination):
        with closing(sqlite3.connect(destination)) as target:
            self.db.backup(target)
            target.execute("PRAGMA journal_mode=DELETE")
