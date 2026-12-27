"""Проверка разрешённых имён, типов и функций по локальным XML OData УПП.
Использование: python tools/validate_profile.py metadata.xml service.xml [profile.json]
Без сети, хозяйственных данных и секретов. Проверяется схема, а не смысл запросов.
"""
import json
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

TYPES = {
    "Edm.Guid": "guid", "Edm.String": "string", "Edm.Boolean": "bool",
    "Edm.DateTime": "date", "Edm.Double": "number", "Edm.Decimal": "number",
    "Edm.Int32": "number", "Edm.Int64": "number",
}

def local(node):
    return node.tag.rsplit("}", 1)[-1]

def matching(root, name):
    return (n for n in root.iter() if local(n) == name)

def require(condition, note):
    if not condition:
        raise ValueError(note)

def check_fields(node, fields, label):
    props = {p.get("Name"): p.get("Type") for p in node if local(p) == "Property"}
    for field, kind in fields.items():
        require(TYPES.get(props.get(field)) == kind, f"{label}: {field}: тип отсутствует или не совпадает")

def main():
    if len(sys.argv) not in (3, 4):
        raise SystemExit(__doc__)
    metadata = ET.parse(sys.argv[1]).getroot()
    service = ET.parse(sys.argv[2]).getroot()
    profile_path = Path(sys.argv[3]) if len(sys.argv) == 4 else Path(__file__).resolve().parents[1] / "config/upp13.sources.json"
    cfg = json.loads(profile_path.read_text(encoding="utf-8"))
    sets = {n.get("Name"): n.get("EntityType").split(".")[-1] for n in matching(metadata, "EntitySet")}
    published = {n.get("href") for n in matching(service, "collection")}
    require(set(sets) == published, "Состав EntitySet служебного документа и метаданных различается")
    entities = {n.get("Name"): n for n in matching(metadata, "EntityType")}
    complexes = {n.get("Name"): n for n in matching(metadata, "ComplexType")}
    funcs = {}
    for fn in matching(metadata, "FunctionImport"):
        params = {p.get("Name"): p.get("Type") for p in fn if local(p) == "Parameter"}
        if fn.get("IsSideEffecting") == "false" and "bindingParameter" in params:
            funcs[(params["bindingParameter"].split(".")[-1], fn.get("Name"))] = (fn, params)
    for name, src in cfg["sources"].items():
        entity = src["entity"]
        check_fields(entities[sets[entity]], src["fields"], name)
        for f in src["filter_fields"] + src["required_filters"] + src["order_by"] + src["sum_fields"]:
            require(f in src["fields"], f"{name}: поле не разрешено: {f}")
    for alias, entity in cfg.get("reference_catalogs", {}).items():
        require(entity.startswith("Catalog_") and entity in sets, f"{alias}: справочник не опубликован")
        check_fields(entities[sets[entity]], {"Ref_Key": "guid", "Description": "string", "DeletionMark": "bool"}, alias)
    for name, src in cfg["virtual_sources"].items():
        entity, method = src["entity"], src["function"]
        require(method in ("Balance", "Turnovers", "BalanceAndTurnovers"), f"{name}: недопустимый метод")
        fn, params = funcs[(sets[entity], method)]
        return_type = fn.get("ReturnType").split(".")[-1].rstrip(")")
        check_fields(complexes[return_type], src["fields"], name)
        record = entities[sets[entity + "_RecordType"]]
        check_fields(record, src["filter_fields"], name)
        props = {n.get("Name") for n in record}
        for dim in src["dimensions"]:
            require(dim in props or dim + "_Key" in props, f"{name}: отсутствует измерение {dim}")
        for f in src["required_filters"]:
            require(f in src["filter_fields"], f"{name}: обязательный отбор не разрешён")
        expected = ["Period"] if method == "Balance" else ["StartPeriod", "EndPeriod"]
        require(all(params.get(p) == "Edm.DateTime" for p in expected), f"{name}: некорректные параметры периода")
        require(params.get("Condition") == params.get("Dimensions") == "Edm.String", f"{name}: некорректные параметры отбора виртуальной таблицы")
    print(f"PASS {len(sets)} published sets; {len(cfg['sources'])} ordinary + {len(cfg['virtual_sources'])} virtual sources match metadata")

if __name__ == "__main__":
    main()
