#!/usr/bin/env python3
"""Flatten the original Purlés workbook for the Harmon PIM import profile."""

from __future__ import annotations

import argparse
import csv
from collections import defaultdict
from datetime import date
from decimal import Decimal
import json
from pathlib import Path, PurePosixPath
import re
import sys
import unicodedata
from zipfile import ZipFile

from openpyxl import load_workbook


ID_HEADER = "ID produktu"
CATEGORY_HEADER = "Kategorie"
IMAGE_HEADER = "Zdjęcie główne"
RELATION_HEADER = "Kosmetyki w zestawie"
SOURCE_HEADER = re.compile(r"\(([^()]*)\)$")


def rows(workbook, sheet_name, columns):
    sheet = workbook[sheet_name]
    sheet.reset_dimensions()
    source_rows = sheet.iter_rows(min_row=5, values_only=True)
    titles = next(source_rows, ())
    header_keys = [match.group(1) if isinstance(value, str) and
                   (match := SOURCE_HEADER.search(value)) else None for value in titles]
    if any(header_keys.count(column) != 1 for column in columns):
        raise ValueError(f"{sheet_name}: brakuje wymaganych nagłówków w wierszu 5 lub występują wielokrotnie.")
    indices = [header_keys.index(column) for column in columns]
    for number, row in enumerate(source_rows, 6):
        values = {column: row[index] if index < len(row) else None
                  for column, index in zip(columns, indices)}
        if all(value is None for value in values.values()):
            continue
        if any(isinstance(value, str) and value.startswith("=") for value in values.values()):
            raise ValueError(f"{sheet_name}, wiersz {number}: zamień formuły na wartości.")
        yield values


def index(records, *keys):
    result = {}
    for record in records:
        values = tuple(record[key] for key in keys)
        key = values[0] if len(values) == 1 else values
        if any(not isinstance(value, str) or not value.strip() for value in values):
            raise ValueError(f"Brak klucza tekstowego {keys}.")
        if key in result:
            raise ValueError(f"Powtórzony klucz {key}.")
        result[key] = record
    return result


def group_by_product(records, key, products):
    result = defaultdict(list)
    for record in records:
        product_id = record[key]
        if product_id not in products:
            raise ValueError(f"Odwołanie do produktu spoza arkusza Produkty: {product_id}.")
        result[product_id].append(record)
    return result


def position_order(records, key, product_id):
    positions = [record[key] for record in records]
    if any(type(position) is not int or position < 1 for position in positions):
        raise ValueError(f"{product_id}: nieprawidłowa pozycja w kolumnie {key}.")
    if len(set(positions)) != len(positions):
        raise ValueError(f"{product_id}: powtórzona pozycja w kolumnie {key}.")
    return sorted(records, key=lambda record: record[key])


def split_safe(value, product_id):
    if not isinstance(value, str) or not value.strip() or any(char in value for char in "|\r\n"):
        raise ValueError(f"{product_id}: element listy musi mieć jedną wartość bez separatora |.")
    return value


def category_code(product, assignments):
    labels = [r["category"] for r in position_order(assignments, "position", product["id"])]
    if not labels or not all(isinstance(label, str) and label.strip() for label in labels):
        raise ValueError(f"{product['id']}: brakuje kategorii.")
    if product["productType"] == "produkt":
        labels.insert(0, "Kosmetyki")
    elif product["productType"] != "zestaw" or labels != ["Zestawy"]:
        raise ValueError(f"{product['id']}: typ lub ścieżka kategorii nie pasuje do modelu Purlés.")
    slug = unicodedata.normalize("NFKD", "_".join(["purles", *labels]).lower().replace("ł", "l"))
    return re.sub(r"[^a-z0-9]+", "_", slug.encode("ascii", "ignore").decode("ascii")).strip("_")


def image_name(product_id, image_rows):
    if not image_rows:
        return None
    if len(image_rows) != 1 or image_rows[0]["position"] != 1:
        raise ValueError(f"{product_id}: szablon Purlés przyjmuje jedno zdjęcie główne na kartę.")
    raw = split_safe(image_rows[0]["packagePath"], product_id)
    path = PurePosixPath(raw)
    if path.is_absolute() or ".." in path.parts or "\\" in raw or ":" in raw or path.suffix.lower() not in {".png", ".jpg", ".jpeg", ".webp"}:
        raise ValueError(f"{product_id}: niedozwolona ścieżka zdjęcia.")
    return path.name


def verify_media(path, names):
    with ZipFile(path) as archive:
        files = defaultdict(list)
        for entry in archive.infolist():
            if not entry.is_dir():
                name = PurePosixPath(entry.filename)
                key = unicodedata.normalize("NFC", name.name.casefold())
                files[key].append(name)
    for name in set(names) - {None}:
        matches = files[unicodedata.normalize("NFC", name.casefold())]
        if len(matches) != 1 or matches[0].is_absolute() or ".." in matches[0].parts:
            raise ValueError(f"ZIP musi zawierać dokładnie jedno bezpieczne zdjęcie {name}.")


def attribute_values(product, definitions, options, grouped_values, source, metadata, picture, relations):
    cells = []
    for code, attribute in definitions.items():
        field = attribute["source"]
        kind = attribute["type"]
        product_id = product["id"]
        if field == "values":
            values = grouped_values.get((product_id, code), [])
            if kind in {"select", "multiselect"}:
                if any((code, value) not in options for value in values):
                    raise ValueError(f"{product_id}: nieznana opcja {code}.")
                if len(set(values)) != len(values) or (kind == "select" and len(values) > 1):
                    raise ValueError(f"{product_id}: nadmiar wartości {code}.")
                cell = "|".join(split_safe(value, product_id) for value in values) if values else None
            else:
                if len(values) > 1:
                    raise ValueError(f"{product_id}: {code} wymaga jednej wartości.")
                cell = values[0] if values else None
                if kind == "boolean" and cell is not None:
                    if type(cell) is not bool:
                        raise ValueError(f"{product_id}: {code} musi zawierać wartość logiczną.")
                    cell = "true" if cell else "false"
                if kind == "number" and cell is not None and type(cell) not in (int, float):
                    raise ValueError(f"{product_id}: {code} musi zawierać liczbę.")
        elif field == "meta.generatedAt":
            cell = date.fromisoformat(metadata["generatedAt"]["value"]).isoformat()
        elif field == "images[0]":
            cell = picture
        elif field == "relations":
            cell = "|".join(relations) if relations else None
        elif field == "price":
            amount = Decimal(str(product["price.amount"]))
            if not amount.is_finite() or amount < 0 or amount.quantize(Decimal("0.01")) != amount or product["price.currency"] != "PLN":
                raise ValueError(f"{product_id}: cena musi być kwotą w PLN z dokładnością do grosza.")
            cell = f"{amount:.2f} PLN"
        elif field in source:
            cell = source[field]
        elif field in product:
            cell = product[field]
        elif kind == "textarea":
            cell = None
        else:
            raise ValueError(f"{code}: nieobsługiwane źródło {field}.")
        if code in {"store_id", "brand_code"} and cell is not None and not isinstance(cell, str):
            raise ValueError(f"{product_id}: {code} musi pozostać tekstem.")
        cells.append(cell)
    return cells


def prepare(path, media_path):
    workbook = load_workbook(path, read_only=True, data_only=False, keep_links=False)
    try:
        products = index(rows(workbook, "Produkty", ("id", "storeId", "brandCode", "name", "productType",
                                                          "line", "capacity", "price.amount", "price.currency", "url")), "id")
        if not products:
            raise ValueError("Arkusz Produkty jest pusty.")
        definitions = index(rows(workbook, "Atrybuty", ("code", "label", "group", "type", "scope",
                                                             "required", "source", "notes")), "code")
        options = index(rows(workbook, "Opcje", ("attribute", "code", "label", "sourceUrl")), "attribute", "code")
        content = index(rows(workbook, "Treści", ("productId", "fieldCode", "content")), "productId", "fieldCode")
        categories = group_by_product(rows(workbook, "Kategorie", ("productId", "position", "category")), "productId", products)
        images = group_by_product(rows(workbook, "Zdjęcia", ("productId", "position", "packagePath")), "productId", products)
        links = group_by_product(rows(workbook, "Relacje", ("sourceProductId", "relationType", "targetProductId",
                                                          "targetPosition")), "sourceProductId", products)
        metadata = index(rows(workbook, "Metadane", ("key", "value")), "key")
        grouped_values = defaultdict(list)
        for row in rows(workbook, "Wartości", ("productId", "attribute", "value")):
            key = row["productId"], row["attribute"]
            if key[0] not in products or key[1] not in definitions:
                raise ValueError(f"Wartość przypisana do nieznanego produktu lub atrybutu: {key}.")
            grouped_values[key].append(row["value"])
    finally:
        workbook.close()

    mapping = {ID_HEADER: "sku"}
    for code, definition in definitions.items():
        label = {"asset": IMAGE_HEADER, "relation": RELATION_HEADER}.get(definition["type"], definition["label"])
        if not isinstance(label, str) or not label.strip() or "." in label or label in mapping:
            raise ValueError(f"{code}: nagłówek importu jest niedozwolony lub powtórzony.")
        mapping[label] = code
    mapping[CATEGORY_HEADER] = "__category__"

    matrix = []
    media_names = []
    for product_id, product in products.items():
        sources = {field: row["content"] for (pid, field), row in content.items() if pid == product_id}
        targets = []
        for relation in position_order(links[product_id], "targetPosition", product_id):
            target = relation["targetProductId"]
            if (relation["relationType"] != "zawiera" or target not in products or target == product_id
                    or target in targets or product["productType"] != "zestaw" or products[target]["productType"] != "produkt"):
                raise ValueError(f"{product_id}: nieprawidłowy składnik zestawu {target}.")
            targets.append(split_safe(target, product_id))
        picture = image_name(product_id, images[product_id])
        media_names.append(picture)
        values = attribute_values(product, definitions, options, grouped_values, sources, metadata, picture, targets)
        matrix.append([product_id, *values, category_code(product, categories[product_id])])
    if media_path is not None:
        verify_media(media_path, media_names)
    return {"mapping": mapping, "rows": matrix}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("workbook", type=Path, help="Oryginalny Excel Purlés z nagłówkami w wierszu 5")
    parser.add_argument("output", type=Path, help="Nowy plik CSV do PIM lub plik JSON dla generatora XLSX")
    parser.add_argument("--media-zip", type=Path, help="Sprawdź, czy ZIP zawiera wszystkie zdjęcia")
    args = parser.parse_args()
    if args.output.exists() or args.output.suffix.lower() not in {".csv", ".json"}:
        parser.error("Podaj nową ścieżkę pliku .csv lub .json.")
    try:
        data = prepare(args.workbook, args.media_zip)
        if args.output.suffix.lower() == ".json":
            with args.output.open("x", encoding="utf-8") as file:
                json.dump(data, file, ensure_ascii=False)
        else:
            with args.output.open("x", encoding="utf-8-sig", newline="") as file:
                writer = csv.writer(file, delimiter=";")
                writer.writerow(data["mapping"])
                writer.writerows(data["rows"])
    except (OSError, ValueError, KeyError) as error:
        print(str(error), file=sys.stderr)
        return 1
    print(f"Przygotowano {len(data['rows'])} kart i {len(data['mapping'])} kolumn.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
