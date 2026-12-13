#!/usr/bin/env python3
"""Group 7: extract the REAL database schema from database/migrations.

Parses Schema::create('table', ...) blocks for table names + columns, and
foreignId('x')->constrained('y') / ->references()->on() for foreign keys.
Writes docs/diagrams/_schema.json (tables + fks) for the diagram generators.
No invented tables: every entry comes from a migration file in this repo.
Usage: python3 scripts/g7-extract-schema.py
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MIG = ROOT / "database" / "migrations"
OUT = ROOT / "docs" / "diagrams" / "_schema.json"

CREATE_RE = re.compile(r"Schema::create\(\s*'([^']+)'")
# $table->foreignId('employee_id')->constrained('employees')->...
FK_CONSTRAINED_RE = re.compile(
    r"->foreignId\(\s*'([^']+)'\s*\)[^;]*?->constrained\(\s*(?:'([^']+)')?\s*\)"
)
# $table->foreign('a')->references('b')->on('t') and multi-col variants
FK_REF_RE = re.compile(
    r"->foreign\(\s*(?:'([^']+)'|\[([^\]]+)\])\s*(?:,\s*'[^']*')?\s*\)[^;]*?->references\(\s*(?:'([^']+)'|\[([^\]]+)\])\s*\)[^;]*?->on\(\s*'([^']+)'\s*\)"
)
COLUMN_RE = re.compile(
    r"\$table->(id|uuid|string|text|integer|unsignedInteger|unsignedBigInteger|unsignedSmallInteger|smallInteger|tinyInteger|mediumInteger|bigInteger|boolean|date|dateTime|dateTimeTz|timestamp|timestampTz|time|year|decimal|double|float|json|enum|char|binary|ipAddress|macAddress|foreignId|morphs)\(\s*'([^']+)'"
)
DROP_RE = re.compile(r"Schema::dropIfExists\(\s*'([^']+)'")


def parse_migration(path):
    text = path.read_text(encoding="utf-8", errors="ignore")
    tables = {}
    # Split into create blocks by locating each Schema::create and taking
    # text up to the matching "});" at brace depth 1 (good enough: blocks
    # contain no nested "});" at depth 0 except closures we track simply).
    for m in CREATE_RE.finditer(text):
        table = m.group(1)
        start = m.end()
        # find the closing "});" of the closure: scan for balanced braces
        depth = 0
        i = start
        end = len(text)
        while i < len(text):
            ch = text[i]
            if ch == "{":
                depth += 1
            elif ch == "}":
                depth -= 1
                if depth == 0:
                    end = i
                    break
            i += 1
        block = text[start:end]
        cols = []
        for cm in COLUMN_RE.finditer(block):
            cols.append({"name": cm.group(2), "type": cm.group(1)})
        fks = []
        for fm in FK_CONSTRAINED_RE.finditer(block):
            col = fm.group(1)
            ref_table = fm.group(2)
            if ref_table is None:
                # constrained() with no arg: table = plural of col minus _id
                base = col[:-3] if col.endswith("_id") else col
                ref_table = base + "s" if not base.endswith("s") else base
                # known irregular plurals in this repo
                ref_table = {
                    "categor": "categories",
                    "compan": "companies",
                }.get(ref_table, ref_table)
            fks.append({"column": col, "references_table": ref_table, "references_column": "id"})
        for fm in FK_REF_RE.finditer(block):
            cols_raw = fm.group(1) or fm.group(2) or ""
            ref_cols_raw = fm.group(3) or fm.group(4) or ""
            ref_table = fm.group(5)
            cols_list = [c.strip().strip("'\" ") for c in cols_raw.split(",")]
            ref_list = [c.strip().strip("'\" ") for c in ref_cols_raw.split(",")]
            for c, rc in zip(cols_list, ref_list):
                fks.append({"column": c, "references_table": ref_table, "references_column": rc})
        # de-duplicate fks by (column, references_table)
        seen = set()
        uniq = []
        for fk in fks:
            k = (fk["column"], fk["references_table"])
            if k not in seen:
                seen.add(k)
                uniq.append(fk)
        tables.setdefault(table, {"file": path.name, "columns": cols, "foreign_keys": uniq})
        # merge columns if table re-created (e.g. later migration redefines)
        if tables[table]["file"] != path.name:
            existing_cols = {c["name"] for c in tables[table]["columns"]}
            for c in cols:
                if c["name"] not in existing_cols:
                    tables[table]["columns"].append(c)
    # A table is only "not live" if a LATER migration drops it in up().
    # down() methods drop their own tables by design and must be ignored:
    # only count dropIfExists calls that appear BEFORE the "function down"
    # marker in the file.
    text = path.read_text(encoding="utf-8", errors="ignore")
    up_text = text.split("function down", 1)[0]
    return tables, set(DROP_RE.findall(up_text))


def main():
    all_tables = {}
    dropped = set()
    files = sorted(MIG.glob("*.php"))
    for path in files:
        tables, drops = parse_migration(path)
        dropped |= drops
        for name, info in tables.items():
            if name in all_tables:
                # keep first definition file; merge columns/fks
                cur = all_tables[name]
                have_cols = {c["name"] for c in cur["columns"]}
                for c in info["columns"]:
                    if c["name"] not in have_cols:
                        cur["columns"].append(c)
                have_fk = {(f["column"], f["references_table"]) for f in cur["foreign_keys"]}
                for f in info["foreign_keys"]:
                    if (f["column"], f["references_table"]) not in have_fk:
                        cur["foreign_keys"].append(f)
            else:
                all_tables[name] = info
    # A table dropped later and never re-created is not in the live schema.
    live = {k: v for k, v in all_tables.items() if k not in dropped}
    # Supplement: the Spatie permission migration builds table names from
    # $tableNames (config/permission.php defaults), so the literal-string
    # parser above cannot see them. Names + relations verified by reading
    # database/migrations/2026_11_30_065512_create_permission_tables.php.
    live.setdefault("permissions", {"file": "2026_11_30_065512_create_permission_tables.php (variable table name)", "columns": [{"name": "id", "type": "id"}, {"name": "name", "type": "string"}, {"name": "guard_name", "type": "string"}], "foreign_keys": []})
    live.setdefault("roles", {"file": "2026_11_30_065512_create_permission_tables.php (variable table name)", "columns": [{"name": "id", "type": "id"}, {"name": "name", "type": "string"}, {"name": "guard_name", "type": "string"}], "foreign_keys": []})
    live.setdefault("model_has_permissions", {"file": "2026_11_30_065512_create_permission_tables.php (variable table name)", "columns": [{"name": "permission_id", "type": "unsignedBigInteger"}, {"name": "model_type", "type": "string"}, {"name": "model_id", "type": "unsignedBigInteger"}], "foreign_keys": [{"column": "permission_id", "references_table": "permissions", "references_column": "id"}]})
    live.setdefault("model_has_roles", {"file": "2026_11_30_065512_create_permission_tables.php (variable table name)", "columns": [{"name": "role_id", "type": "unsignedBigInteger"}, {"name": "model_type", "type": "string"}, {"name": "model_id", "type": "unsignedBigInteger"}], "foreign_keys": [{"column": "role_id", "references_table": "roles", "references_column": "id"}]})
    live.setdefault("role_has_permissions", {"file": "2026_11_30_065512_create_permission_tables.php (variable table name)", "columns": [{"name": "permission_id", "type": "unsignedBigInteger"}, {"name": "role_id", "type": "unsignedBigInteger"}], "foreign_keys": [{"column": "permission_id", "references_table": "permissions", "references_column": "id"}, {"column": "role_id", "references_table": "roles", "references_column": "id"}]})
    data = {"migration_files": len(files), "tables": live}
    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(json.dumps(data, indent=2), encoding="utf-8")
    fk_total = sum(len(t["foreign_keys"]) for t in live.values())
    print(f"migrations: {len(files)}  tables: {len(live)}  foreign keys: {fk_total}")
    print(f"wrote {OUT}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
