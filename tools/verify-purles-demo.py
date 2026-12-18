#!/usr/bin/env python3
"""Compare the Purlés source pack with the live catalog using the demo role."""

import argparse
import base64
import csv
import hashlib
import io
import json
import sys
from collections import defaultdict
from concurrent.futures import ThreadPoolExecutor
from decimal import Decimal
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener


def condition(attribute, operator, value=None):
    query = {"attr": attribute, "op": operator}
    if value is not None:
        query["value"] = value
    return query


SKIN_FILTER = {
    "operator": "AND",
    "conditions": [
        condition("product_line", "=", "exosome_revital_system"),
        condition("skin_types", "contains", "wrazliwa"),
        condition("benefits", "contains", "nawilzanie"),
        condition("vegan", "= TRUE"),
    ],
}
START_COLUMNS = ["code", "brand_code", "name", "product_line", "pack_label", "price", "completeness"]
DEMO_PRESETS = [
    ("Katalog Purlés", "Purlés catalog", 5, condition("store_id", "IS NOT EMPTY"), START_COLUMNS),
    ("Zestawy Purlés", "Purlés bundles", 10, condition("product_kind", "=", "zestaw"),
     ["code", "store_id", "name", "product_line", "price", "completeness"]),
    ("Exosome · skóra wrażliwa", "Exosome · sensitive skin", 15,
     {**SKIN_FILTER, "scope": {"locale": "pl"}},
     ["code", "brand_code", "name", "product_line", "pack_label", "unit_volume_ml", "vegan"]),
    ("SPF 50", "SPF 50", 20, condition("sun_protection", "=", "spf_50"),
     ["brand_code", "name", "product_line", "pack_label", "sun_protection"]),
    ("SPF 50+", "SPF 50+", 25, condition("sun_protection", "=", "spf_50_plus"),
     ["brand_code", "name", "product_line", "pack_label", "sun_protection"]),
]
EXPORT_FIELDS = ["sku", "brand_code", "name", "product_line", "skin_types",
                 "benefits", "sun_protection", "unit_volume_ml"]
EXPORT_PRODUCTS = ["purles-96089", "purles-96071", "purles-96125"]
OPTION_FIELDS = {"select", "multiselect"}
VALUE_KEYS = {"select": "option_code", "multiselect": "option_codes", "asset": "asset_id"}
DEMO_EMAIL = "demo@purles.example"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class ApiError(Exception):
    pass


class Api:
    def __init__(self, base, tenant, password):
        parsed = urlsplit(base)
        is_remote = parsed.netloc == "purles.app.harmonpim.pl" and parsed.scheme == "https"
        is_local = parsed.hostname in {"localhost", "127.0.0.1", "purles-demo.localhost"}
        if not (is_remote or is_local) or parsed.path not in ("", "/") or parsed.query or parsed.fragment:
            raise ValueError("Użyj adresu HTTPS Purlés lub lokalnej instancji.")
        self.base = base.rstrip("/")
        self.token = None
        self.opener = build_opener(NoRedirect())
        self.token = self.json("/api/auth/login", "POST", {"email": DEMO_EMAIL, "password": password})["token"]
        self.identity = self.json("/api/auth/me")
        if self.identity["tenant"]["code"] != tenant or self.identity["email"] != DEMO_EMAIL:
            raise ValueError("Odpowiedź /api/auth/me nie potwierdziła wskazanego tenanta i konta demo.")

    def request(self, path, method="GET", body=None, accept="application/ld+json, application/json",
                status=200, authenticate=True):
        parsed = urlsplit(path)
        if parsed.scheme or parsed.netloc or not parsed.path.startswith("/api/"):
            raise ValueError("API musi wskazywać na bieżącą instancję.")
        headers = {"Accept": accept}
        if authenticate and self.token:
            headers["Authorization"] = f"Bearer {self.token}"
        data = None
        if body is not None:
            data = json.dumps(body, ensure_ascii=False).encode()
            headers["Content-Type"] = "application/json"
        request = Request(self.base + path, data=data, method=method, headers=headers)
        try:
            response = self.opener.open(request, timeout=30)
        except HTTPError as error:
            response = error
        with response:
            payload = response.read()
            if response.status != status:
                detail = ""
                if not parsed.path.startswith(("/api/auth/", "/api/assets/")):
                    try:
                        detail_body = json.loads(payload)
                        detail = detail_body.get("detail", detail_body.get("message", ""))
                    except (ValueError, AttributeError):
                        pass
                raise ApiError(f"{method} {parsed.path}: HTTP {response.status} {detail}".rstrip())
            return payload, response.headers

    def json(self, path, method="GET", body=None, status=200):
        return json.loads(self.request(path, method, body, status=status)[0])


def members(response):
    return response.get("member", response.get("hydra:member", []))


def label(labels, fallback=None):
    return labels.get("pl", labels.get("pl_PL", fallback)) if isinstance(labels, dict) else labels


def activity(api, path, jobs):
    # Avoid saturating the tenant's PHP workers while checking every record.
    with ThreadPoolExecutor(max_workers=4) as executor:
        return dict(zip(jobs, executor.map(path, jobs.values())))


def present(slot, key="value"):
    return slot.get(key) if isinstance(slot, dict) else slot


def source_data(input_dir):
    model = json.loads((input_dir / "model.json").read_text())
    catalog = json.loads((input_dir / "katalog.json").read_text())
    products = {p["id"]: p for p in catalog["products"]}
    values = defaultdict(list)
    for row in model["values"]:
        values[row["productId"], row["attribute"]].append(row["value"])
    return model, catalog, products, values


def configure_views(api):
    endpoint = "/api/smart-filter-presets"
    presets = api.json(endpoint + "?resource=product")["data"]
    for name_pl, name_en, order, query, columns in DEMO_PRESETS:
        existing = [row for row in presets if row["name"].get("pl") == name_pl]
        if len(existing) > 1:
            raise ValueError(f"Wiele widoków o nazwie {name_pl}.")
        spec = {"name": {"pl": name_pl, "en": name_en}, "icon": "layers", "query": query,
                "columns": [{"key": column} for column in columns], "sort_order": order}
        if not existing:
            row = api.json(endpoint, "POST", {**spec, "resource": "product"}, status=201)
        else:
            row = existing[0]
            if any(row.get(key) != value for key, value in spec.items()):
                row = api.json(f"{endpoint}/{row['id']}", "PATCH", spec)
        print(f"Widok dostępny na koncie demo: {row['name']['pl']}")


def product_details(api, product_id):
    product = api.json(f"/api/products/{product_id}")
    assets = members(api.json(f"/api/products/{product_id}/assets"))
    for asset in assets:
        try:
            image, headers = api.request(asset["previewUrl"], accept="image/*", authenticate=False)
            asset["preview_verified"] = bool(image) and headers.get_content_type().startswith("image/")
        except ApiError:
            asset["preview_verified"] = False
    return {
        "product": product,
        "assets": assets,
        "categories": api.json(f"/api/products/{product_id}/categories"),
        "forward": api.json(f"/api/objects/{product_id}/relations")["relationAttributes"],
        "reverse": api.json(f"/api/objects/{product_id}/relations/reverse")["reverseRelations"],
    }


def category_labels(categories):
    names_by_path = {
        row["path"]: present(row["attributesIndexed"]["name"])
        for row in categories if row.get("path") is not None
    }
    by_id = {}
    for row in categories:
        path = row.get("path")
        if path not in names_by_path:
            continue
        chunks = path.split(".")
        by_id[row["id"]] = [names_by_path.get(".".join(chunks[:i])) for i in range(1, len(chunks) + 1)]
    return by_id


def normalized_price(amount):
    return Decimal(str(amount)) if amount is not None else None


def expected_value(attribute, catalog, product, values):
    source = attribute["source"]
    if source == "values":
        values = values[product["id"], attribute["code"]]
        return values if values and attribute["type"] == "multiselect" else next(iter(values), None)
    if source == "meta.generatedAt":
        return catalog["meta"]["generatedAt"]
    return product.get(source)


def codes_from_search(api, query=None, dsl=None):
    params = {"perPage": 100}
    if query is not None:
        params["query"] = query
    if dsl is not None:
        params["q"] = base64.b64encode(json.dumps(dsl).encode()).decode()
    response = api.json("/api/search/products?" + urlencode(params))
    return sorted(hit["code"] for hit in response["hits"])


def export_selection(api, snapshot, dictionary, output_dir, report, products, values):
    product_ids = [snapshot[code]["id"] for code in EXPORT_PRODUCTS]
    spec = {"entity_type": "product", "format": "csv", "target_scope": "selected",
            "selected_columns": EXPORT_FIELDS, "selected_object_ids": product_ids,
            "include_variants": False}
    content, headers = api.request("/api/products/export", "POST", spec, "text/csv, application/json")
    if headers.get_content_type() != "text/csv":
        raise ApiError("Eksport nie zwrócił pliku CSV.")
    (output_dir / "eksport-natywny.csv").write_bytes(content)
    sample = content.decode("utf-8-sig")
    reader = csv.DictReader(io.StringIO(sample), dialect=csv.Sniffer().sniff(sample, delimiters=",;\t"))
    rows = list(reader)
    report.check("ID wyeksportowanych kart", sorted(EXPORT_PRODUCTS), sorted(row["sku"] for row in rows))
    for row in rows:
        code = row["sku"]
        if code not in products:
            continue
        report.check(f"{code}: Numer Purlés w CSV", products[code]["brandCode"], row["brand_code"])
        for field in sorted(set(dictionary) & set(EXPORT_FIELDS)):
            options = row[field].split("|") if row[field] else []
            report.check(f"{code}: {field} w CSV", values[code, field], options)
            row[field] = " | ".join(dictionary[field][option] for option in options)
    with (output_dir / "eksport-etykiety-pl.csv").open("w", encoding="utf-8-sig", newline="") as output:
        writer = csv.writer(output, delimiter=";")
        writer.writerow(["Kod techniczny", "Numer Purlés", "Nazwa", "Linia produktowa",
                         "Rodzaj skóry", "Działanie", "Ochrona SPF", "Objętość jednej sztuki (ml)"])
        writer.writerows([row[field] for field in EXPORT_FIELDS] for row in rows)
    return {"liczba_kart": len(rows), "numery": sorted(row["brand_code"] for row in rows)}


class Report:
    def __init__(self):
        self.discrepancies = []

    def check(self, item, expected, actual):
        if expected != actual:
            self.discrepancies.append({"pole": item, "oczekiwano": expected, "odczytano": actual})


def verify(api, input_dir, output_dir, previous, foreign_id, export):
    model, catalog, products, values = source_data(input_dir)
    report = Report()
    identity = api.identity
    report.check("administrator platformy", [],
                 [role for role in identity["roles"] if "SUPER_ADMIN" in role or "PLATFORM" in role])
    api.request("/api/roles", status=403)
    if foreign_id is not None:
        api.request(f"/api/products/{foreign_id}", status=404)

    rows = members(api.json("/api/products?itemsPerPage=100"))
    ids = {row["code"]: row["id"] for row in rows}
    report.check("liczba kart na liście API", len(products), len(rows))
    report.check("klucze kart", sorted(products), sorted(ids))
    categories = category_labels(members(api.json("/api/categories?pagination=false")))
    details = activity(api, lambda item_id: product_details(api, item_id), ids)

    expected_dictionary = defaultdict(dict)
    for row in model["options"]:
        expected_dictionary[row["attribute"]][row["code"]] = row["label"]
    dictionary = activity(api, lambda attr: {
        option["code"]: label(option["label"])
        for option in members(api.json(f"/api/attributes/{attr}/options"))
    }, {key: key for key in expected_dictionary})
    for attr, expected in expected_dictionary.items():
        report.check(f"słownik {attr}", dict(expected), dictionary[attr])

    counts = {attr["code"]: {"etykieta": attr["label"], "oczekiwano": attr["filled"], "odczytano": 0}
              for attr in model["attributes"]}
    incoming = defaultdict(list)
    for product in products.values():
        for group in product["relations"]:
            for target in group["targetIds"]:
                incoming[target].append(product["id"])

    snapshot = {}
    for code, product in products.items():
        if code not in details:
            continue
        row = details[code]
        indexed = row["product"]["attributesIndexed"]
        requested_targets = [target for group in product["relations"] for target in group["targetIds"]]
        relations = [item for group in row["forward"] if group["attribute"]["code"] == "bundle_components"
                     for item in group["relations"]]
        report.check(f"{code}: kolejność składników", [ids.get(target) for target in requested_targets],
                     [item["targetObjectId"] for item in relations])
        reverse = sorted(item["code"] for group in row["reverse"] if group["attribute"]["code"] == "bundle_components"
                         for item in group["sources"])
        report.check(f"{code}: zestawy zwrotne", sorted(incoming[code]), reverse)

        assignments = row["categories"]["assignments"]
        target_category = (["Purlés"] + (["Kosmetyki"] if product["productType"] == "produkt" else [])
                           + product["categories"])
        report.check(f"{code}: kategorie", [target_category],
                     [categories.get(item["categoryId"]) for item in assignments])
        report.check(f"{code}: kategoria główna", target_category,
                     categories.get(row["categories"]["primaryCategoryId"]))
        assets = row["assets"]
        report.check(f"{code}: zdjęcia w galerii", [Path(image["path"]).name for image in product["images"]],
                     [asset["originalFilename"] for asset in assets])
        for asset in assets:
            report.check(f"{code}: miniatura {asset['originalFilename']}", [True, "ready"],
                         [asset["preview_verified"], asset["thumbnailsStatus"]])
        report.check(f"{code}: kompletność", 100, row["product"]["completenessPct"])
        for attribute in model["attributes"]:
            attr = attribute["code"]
            kind = attribute["type"]
            slot = indexed.get(attr)
            actual = present(slot, VALUE_KEYS.get(kind, "value"))
            if kind == "asset":
                expected = assets[0]["id"] if (assets and product["images"]) else None
            elif kind == "relation":
                expected, actual = requested_targets or None, relations or None
            elif kind == "price":
                expected = expected_value(attribute, catalog, product, values)
                actual = {key: slot.get(key) for key in ("amount", "currency")} if isinstance(slot, dict) else None
            else:
                expected = expected_value(attribute, catalog, product, values)

            if kind not in {"relation"}:
                if kind == "price" and expected is not None and actual is not None:
                    report.check(f"{code}: {attr} waluta", expected["currency"], actual["currency"])
                    report.check(f"{code}: {attr} kwota", normalized_price(expected["amount"]),
                                 normalized_price(actual["amount"]))
                else:
                    report.check(f"{code}: {attr}", expected, actual)
                if slot is not None:
                    report.check(f"{code}: {attr} pochodzenie", "import", slot.get("provenance"))
            if actual is not None and actual != [] and actual != "":
                counts[attr]["odczytano"] += 1
                counts[attr].setdefault("przykład", actual if kind != "relation" else requested_targets)

        snapshot[code] = {"id": ids[code],
                          "assets": [asset["id"] for asset in assets],
                          "relations": [relation["id"] for relation in relations],
                          "categories": [item["categoryId"] for item in assignments]}

    for attr, info in counts.items():
        report.check(f"liczność {attr}", info["oczekiwano"], info["odczytano"])
    if previous is not None:
        before = json.loads(previous.read_text())["uuid"]
        report.check("UUID i kolejność przypisań po powtórzeniu", before, snapshot)

    tests = {
        "Exosome + wrażliwa + nawilżanie + wegański": (
            sorted(["purles-96089", "purles-96071"]),
            dict(dsl={**SKIN_FILTER, "scope": {"locale": "pl"}})),
        "194 Daily Glow Drops SPF 50": (["purles-96125"], dict(query="194 Daily Glow Drops SPF 50")),
        "Dokładny numer Purlés 194": (["purles-96125"], dict(dsl=condition("brand_code", "=", "194"))),
        "Numer 181": (["purles-96089"], dict(query="181")),
    }
    for option in ("spf_50", "spf_50_plus"):
        expected_codes = sorted(code for code in products if values[code, "sun_protection"] == [option])
        tests[dictionary["sun_protection"].get(option, option)] = (
            expected_codes, dict(dsl=condition("sun_protection", "=", option)))
    observed_search = {}
    for test, (expected, parameters) in tests.items():
        try:
            observed = codes_from_search(api, **parameters)
        except ApiError as error:
            observed = str(error)
        if test in {"Numer 181", "194 Daily Glow Drops SPF 50"} and isinstance(observed, list):
            report.check(f"wyszukiwanie tekstowe {test} zawiera właściwą kartę", True, expected[0] in observed)
        else:
            report.check(f"wyszukiwanie: {test}", expected, observed)
        observed_search[test] = observed

    result = {
        "tenant": identity["tenant"]["code"],
        "role": identity["roles"],
        "uprawnienia": identity["permissions"],
        "produkty": len(ids),
        "aktywa": sum(len(entry["assets"]) for entry in snapshot.values()),
        "relacje": sum(len(entry["relations"]) for entry in snapshot.values()),
        "słowniki": sum(len(options) for options in dictionary.values()),
        "wyraźne_false": sum(
            present(slot) is False for row in details.values()
            for slot in row["product"]["attributesIndexed"].values()),
        "atrybuty": counts,
        "wyszukiwanie": observed_search,
        "uuid": snapshot,
        "powtórzenie": previous is not None,
        "obce_uuid_http_404": foreign_id is not None,
        "administracja_http_403": True,
        "rozbieżności": report.discrepancies,
    }
    if export:
        try:
            result["eksport"] = export_selection(api, snapshot, dictionary, output_dir, report, products, values)
        except (ApiError, csv.Error, KeyError) as error:
            report.check("eksport", "Poprawny plik z trzema kartami", str(error))
    output_path = output_dir / "porownanie-api.json"
    output_path.write_text(json.dumps(result, indent=2, ensure_ascii=False, default=str) + "\n")
    print(f"{len(ids)} kart, {result['aktywa']} zdjęć, {result['relacje']} relacji, "
          f"{len(report.discrepancies)} rozbieżności – {output_path}")
    return int(bool(report.discrepancies))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--url", default="https://purles.app.harmonpim.pl")
    parser.add_argument("--tenant", choices=("purles", "purles-demo"), default="purles")
    parser.add_argument("--password-file", type=Path, required=True)
    parser.add_argument("--input", type=Path)
    parser.add_argument("--output", type=Path)
    parser.add_argument("--configure-views", action="store_true")
    parser.add_argument("--previous", type=Path)
    parser.add_argument("--foreign-product-id")
    parser.add_argument("--export", action="store_true")
    args = parser.parse_args()
    if not args.configure_views and (args.input is None or args.output is None):
        parser.error("Podaj --input i --output lub użyj --configure-views.")
    if (args.input is None) != (args.output is None):
        parser.error("--input i --output są wymagane razem.")
    api = Api(args.url, args.tenant, args.password_file.read_text().rstrip("\r\n"))
    if args.configure_views:
        configure_views(api)
    if args.output is not None:
        args.output.mkdir(parents=True, exist_ok=True)
        return verify(api, args.input, args.output, args.previous, args.foreign_product_id, args.export)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ApiError, OSError, ValueError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
