#!/usr/bin/env python3
"""Validate and run the saved catalog import on the Purlés tenant."""

from __future__ import annotations

import argparse
from collections import Counter
import csv
import getpass
import json
import mimetypes
from pathlib import Path
import re
import subprocess
import sys
from tempfile import TemporaryDirectory
import time
from urllib.error import HTTPError, URLError
from urllib.request import HTTPRedirectHandler, Request, build_opener
from uuid import uuid4


BASE_URL = "https://purles.app.harmonpim.pl"
PROFILE_CODE = "purles-pelny-import-katalogu"
DEFAULT_EMAIL = "operator@purles.example"
FINISHED = {"success", "partial", "failed", "cancelled", "paused", "rolled_back"}


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class CatalogImportError(Exception):
    pass


class Api:
    def __init__(self, email, password):
        self.opener = build_opener(NoRedirect())
        self.token = None
        self.token = self.request("/api/auth/login", payload={"email": email, "password": password})["token"]
        identity = self.request("/api/auth/me")
        if identity["tenant"]["code"] != "purles" or identity["email"] != email:
            raise CatalogImportError("Serwer nie potwierdził konta wskazanego do importu na tenancie Purlés.")

    def request(self, path, *, payload=None, fields=None, files=None, method=None):
        if not path.startswith("/api/"):
            raise ValueError("Nieprawidłowa ścieżka API.")
        headers = {"Accept": "application/ld+json, application/json"}
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        data = None
        if fields is not None:
            boundary = uuid4().hex
            data = multipart(boundary, fields, files or {})
            headers["Content-Type"] = f"multipart/form-data; boundary={boundary}"
        elif payload is not None:
            data = json.dumps(payload, ensure_ascii=False).encode()
            headers["Content-Type"] = "application/json"
        request = Request(BASE_URL + path, data=data, headers=headers, method=method)
        try:
            with self.opener.open(request, timeout=55) as response:
                return json.load(response) if response.status != 204 else None
        except HTTPError as error:
            detail = ""
            with error:
                if not path.startswith("/api/auth/"):
                    try:
                        problem = json.load(error)
                        detail = problem.get("detail", problem.get("message", ""))
                    except (ValueError, AttributeError):
                        pass
            raise CatalogImportError(f"{path} zwróciło HTTP {error.code}. {detail}".rstrip()) from None


def multipart(boundary, fields, files):
    chunks = []
    for key, value in fields.items():
        chunks.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
    for key, path in files.items():
        name = re.sub(r'[^a-zA-Z0-9._-]', '_', path.name)
        kind = mimetypes.guess_type(name)[0] or "application/octet-stream"
        chunks.extend([
            (f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"; filename="{name}"\r\n'
             f'Content-Type: {kind}\r\n\r\n').encode(),
            path.read_bytes(),
            b"\r\n",
        ])
    chunks.append(f"--{boundary}--\r\n".encode())
    return b"".join(chunks)


def find_code(api, path, code):
    response = api.request(path + "?itemsPerPage=100")
    for item in response.get("member", response.get("hydra:member", [])):
        if item["code"] == code:
            return item
    raise CatalogImportError(f"Na koncie Purlés brakuje pozycji {code} w {path}.")


def require_product_ids(source, delimiter, identity_header):
    def check(rows):
        headers = next(rows, ())
        if headers.count(identity_header) != 1:
            raise CatalogImportError(f"W pierwszym wierszu potrzebna jest jedna kolumna {identity_header}.")
        column = headers.index(identity_header)
        for number, row in enumerate(rows, 2):
            if not any(value is not None and value != "" for value in row):
                continue
            if column >= len(row) or not isinstance(row[column], str) or not row[column].strip():
                raise CatalogImportError(f"Wiersz {number} wymaga stabilnego ID produktu w formacie tekstowym.")

    if source.suffix.lower() == ".csv":
        with source.open(encoding="utf-8-sig", newline="") as stream:
            check(csv.reader(stream, delimiter=delimiter))
    else:
        from openpyxl import load_workbook

        workbook = load_workbook(source, read_only=True, keep_links=False)
        try:
            check(workbook.worksheets[0].values)
        finally:
            workbook.close()


def preview_and_validate(api, profile, source):
    target = find_code(api, "/api/object_types", profile["target_object_type_code"])
    settings = {"encoding": profile["encoding"], "delimiter": profile["delimiter"]}
    mapping = profile["column_mapping"]
    identity_headers = [header for header, code in mapping.items() if code == "sku"]
    if len(identity_headers) != 1:
        raise CatalogImportError("Mapowanie profilu musi zawierać dokładnie jedną kolumnę ID produktu.")
    require_product_ids(source, profile["delimiter"], identity_headers[0])
    preview = api.request("/api/import-sessions/parse-preview", fields=settings, files={"file": source})
    present = Counter(preview["headers"])
    expected = Counter(mapping.keys())
    if present != expected:
        missing, extra = list((expected - present).elements()), list((present - expected).elements())
        raise CatalogImportError(f"Nagłówki nie pasują do profilu. Brakujące: {missing}. Nadmiarowe: {extra}.")
    if not preview["total_rows"]:
        raise CatalogImportError("Plik nie ma wierszy z produktami.")
    fields = {
        **settings,
        "target_object_type_id": target["id"],
        "mapping": json.dumps(mapping, ensure_ascii=False),
        "staged_file_id": preview["staged_file_id"],
    }
    result = api.request("/api/import-sessions/validate-dry-run", fields=fields)
    print(f"Podgląd: {preview['sheet_name'] or source.name}, {preview['total_rows']} wierszy, {len(present)} kolumn.")
    print(f"Walidacja: {result['success_count']} poprawnych wierszy, {result['error_count']} z błędami.")
    issues = Counter((item["level"], item["error_type"], item["column_name"]) for item in result["all_errors"])
    for (level, kind, column), count in issues.items():
        print(f"  {level}: {kind}, {column or 'wiersz'} ({count})")
    if result["error_count"]:
        raise CatalogImportError("Popraw błędy wskazane w walidacji przed uruchomieniem importu.")
    if result["truncated"] or result["total_rows"] != preview["total_rows"]:
        raise CatalogImportError("Walidacja nie objęła całego pliku. Podziel go na osobne pliki po maksymalnie 1000 wierszy.")
    return fields


def run_import(api, profile, profile_id, fields, media):
    start = api.request("/api/import-sessions", fields={
        **fields,
        "profile_id": profile_id,
        "mode": profile["mode"],
        "create_missing_options": "0",
        "image_source": profile["image_source"],
    }, files={"zip_file": media})
    session_id = start["id"]
    print(f"Sesja importu {session_id}", flush=True)
    deadline = time.monotonic() + 300
    while True:
        result = api.request(f"/api/import-sessions/{session_id}")
        if result["status"] in FINISHED:
            return result
        if time.monotonic() >= deadline:
            raise CatalogImportError(f"Sesja {session_id} wciąż trwa. Jej postęp jest dostępny w panelu importu Purlés.")
        time.sleep(2)


def import_file(args, source):
    password = (args.password_file.read_text().rstrip("\r\n") if args.password_file
                else getpass.getpass(f"Hasło {args.email}: "))
    api = Api(args.email, password)
    saved = find_code(api, "/api/import-profiles", PROFILE_CODE)
    profile = api.request(f"/api/import-profiles/{saved['id']}/export")["profile"]
    if (profile["mode"], profile["image_source"], profile["target_object_type_code"]) != ("UPSERT", "zip", "product"):
        raise CatalogImportError("Profil musi wskazywać produkty, tryb UPSERT i zdjęcia z ZIP-a.")
    fields = preview_and_validate(api, profile, source)
    if not args.apply:
        return 0
    result = run_import(api, profile, saved["id"], fields, args.media_zip)
    print(f"Status {result['status']}. Wiersze przetworzone: {result['processed_rows']}. "
          f"Zapisane: {result['success_count']}, w tym aktualizacje: {result['updated_count']}. "
          f"Zdjęcia: {result['images_downloaded']}, błędy zdjęć: {result['images_failed']}.")
    if result["status"] != "success" or result["images_failed"]:
        if result["error_message"]:
            print(result["error_message"], file=sys.stderr)
        return 1
    return 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Plik XLSX z kartą Import jako pierwszą lub przekonwertowany CSV")
    parser.add_argument("--original", action="store_true", help="Przyjmij oryginalny wieloarkuszowy Excel Purlés i przygotuj go do importu")
    parser.add_argument("--email", default=DEFAULT_EMAIL, help="Adres konta Purlés z zapisanym profilem importu")
    parser.add_argument("--password-file", type=Path, help="Plik z hasłem konta. Bez tej opcji program zapyta o hasło.")
    parser.add_argument("--media-zip", type=Path, help="Lokalny ZIP ze zdjęciami do importu")
    parser.add_argument("--apply", action="store_true", help="Zapisz produkty po walidacji. Domyślnie wykonaj samą walidację.")
    args = parser.parse_args()
    if args.source.suffix.lower() not in {".csv", ".xlsx"} or not args.source.is_file():
        parser.error("Podaj istniejący plik CSV lub XLSX.")
    if args.original and args.source.suffix.lower() != ".xlsx":
        parser.error("Opcja --original wymaga źródłowego pliku XLSX.")
    if args.apply and (args.media_zip is None or args.media_zip.suffix.lower() != ".zip" or not args.media_zip.is_file()):
        parser.error("Do zapisu wskaż istniejące archiwum --media-zip.")

    try:
        if args.original:
            with TemporaryDirectory(prefix="purles-import-") as temp_dir:
                csv_path = Path(temp_dir, "Purles-katalog.csv")
                converter = Path(__file__).with_name("prepare-purles-import.py")
                command = [sys.executable, str(converter), str(args.source), str(csv_path)]
                if args.media_zip is not None:
                    command.extend(["--media-zip", str(args.media_zip)])
                subprocess.run(command, check=True)
                return import_file(args, csv_path)
        return import_file(args, args.source)
    except subprocess.CalledProcessError:
        return 1
    except (CatalogImportError, OSError, URLError, ValueError, KeyError, ModuleNotFoundError) as error:
        print(str(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
