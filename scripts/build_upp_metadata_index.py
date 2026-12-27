"""Создание индекса разрешённых источников поиска из локального файла метаданных OData УПП."""
import argparse
import json
from pathlib import Path
from xml.etree import ElementTree


def kind(node):
    return node.tag.rsplit('}', 1)[-1]


def local_type(name):
    return name.rsplit('.', 1)[-1].rstrip(')')


def build(xml, profile, include_inventory=False):
    if len(xml) > 26_000_000 or b'<!DOCTYPE' in xml or b'<!ENTITY' in xml:
        raise ValueError('Неподдерживаемый формат метаданных')
    root = ElementTree.fromstring(xml)
    buckets = {kind: {} for kind in ('EntitySet', 'EntityType', 'ComplexType', 'Association')}
    functions = {}
    counts = dict.fromkeys(('EntitySet', 'Property', 'Association', 'FunctionImport'), 0)
    for node in root.iter():
        tag = kind(node)
        name = node.get('Name')
        if tag in counts:
            counts[tag] += 1
        if tag in buckets and name:
            buckets[tag][name] = node
        if tag == 'FunctionImport':
            functions[(name, local_type(node.get('ReturnType', '')))] = node
    result = {}
    suffixes = {'Balance': 'Balance', 'Turnovers': 'Turnover', 'BalanceAndTurnovers': 'BalanceAndTurnover'}
    for alias, definition in (profile['sources'] | profile['virtual_sources']).items():
        entity = definition['entity']
        node = buckets['EntitySet'].get(entity)
        if node is None:
            continue
        type_name = local_type(node.get('EntityType', ''))
        function = definition.get('function')
        if function in suffixes:
            candidates = (entity + '_' + suffixes[function], entity + '_B' + suffixes[function][1:])
            mapped = next((name for name in candidates if (function, name) in functions), None)
            if mapped:
                type_name = mapped
        type_node = buckets['EntityType'].get(type_name)
        if type_node is None:
            type_node = buckets['ComplexType'].get(type_name)
        if type_node is None:
            continue
        fields = {}
        relations = {}
        for field in type_node:
            name = field.get('Name')
            if kind(field) == 'Property' and name in definition['fields']:
                fields[name] = field.get('Type', '')
            if kind(field) == 'NavigationProperty' and name + '_Key' in definition['fields']:
                association = buckets['Association'].get(local_type(field.get('Relationship', '')))
                if association is not None:
                    target = next((edge.get('Type') for edge in association if edge.get('Role') == field.get('ToRole')), None)
                    if target:
                        relations[name + '_Key'] = local_type(target)
        result[alias] = {'terms': [entity, definition.get('description', '')], 'fields': fields, 'relations': relations}
    index = {'version': 1, 'metadata_counts': counts, 'sources': result}
    if include_inventory:
        index['inventory'] = {
            'entities': {name: local_type(node.get('EntityType', '')) for name, node in buckets['EntitySet'].items()},
            'types': {
                name: {'fields': {field.get('Name'): field.get('Type') for field in node if kind(field) == 'Property'},
                       'navigation': {field.get('Name'): field.get('Relationship') for field in node
                                      if kind(field) == 'NavigationProperty'}}
                for name, node in (buckets['EntityType'] | buckets['ComplexType']).items()
            },
            'associations': {
                name: [edge.attrib for edge in node if kind(edge)=='End'] for name,node in buckets['Association'].items()
            },
            'functions': [
                {'name': node.get('Name'), 'return': node.get('ReturnType'),
                 'parameters': {child.get('Name'): child.get('Type') for child in node if kind(child)=='Parameter'}}
                for node in root.iter() if kind(node)=='FunctionImport'
            ],
        }
    return index


def add_capabilities(index, capabilities):
    sources=index['sources']
    for block in capabilities.get('blocks',[]):
        if block.get('priority') not in ('P0','P1'):
            continue
        for scenario in block.get('scenarios',[]):
            entry={key:scenario[key] for key in ('id','period','unit','accounting','formula','status') if key in scenario}
            for alias in scenario.get('aliases',[]):
                if alias not in sources:
                    continue
                source=sources[alias]
                source['terms']=list(dict.fromkeys(source['terms']+block.get('terms',[])))
                source.setdefault('methodologies',[]).append(entry)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('metadata', type=Path)
    parser.add_argument('profile', type=Path)
    parser.add_argument('output', type=Path)
    parser.add_argument('--inventory',type=Path,help='Необязательный приватный автономный перечень; хранить вне репозитория проекта')
    args = parser.parse_args()
    if args.metadata.stat().st_size > 26_000_000:
        raise ValueError('Файл метаданных превышает допустимый размер')
    result = build(args.metadata.read_bytes(), json.loads(args.profile.read_text(encoding='utf-8-sig')),args.inventory is not None)
    capabilities=args.profile.with_name('upp13.capabilities.json')
    if capabilities.is_file():
        add_capabilities(result,json.loads(capabilities.read_text(encoding='utf-8-sig')))
    inventory=result.pop('inventory',None)
    with args.output.open('x', encoding='utf-8') as output:
        json.dump(result, output, ensure_ascii=False, indent=2)
        output.write('\n')
    if inventory is not None:
        with args.inventory.open('x',encoding='utf-8') as output:
            json.dump(inventory,output,ensure_ascii=False,separators=(',',':'))
            output.write('\n')
    print(json.dumps({'metadata_counts': result['metadata_counts'], 'indexed_aliases': len(result['sources'])}))


if __name__ == '__main__':
    main()
