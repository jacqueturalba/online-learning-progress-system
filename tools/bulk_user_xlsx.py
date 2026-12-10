import json
import posixpath
import re
import sys
import zipfile
from io import BytesIO
from xml.etree import ElementTree as ET

MAIN = '{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
REL = '{http://schemas.openxmlformats.org/officeDocument/2006/relationships}'
PKG_REL = '{http://schemas.openxmlformats.org/package/2006/relationships}'
CT = '{http://schemas.openxmlformats.org/package/2006/content-types}'


def column_index(reference):
    letters = re.match(r'([A-Z]+)', reference or '')
    if not letters:
        return 0
    value = 0
    for char in letters.group(1):
        value = value * 26 + ord(char) - 64
    return value - 1


def parse(path):
    with zipfile.ZipFile(path, 'r') as book:
        entries = book.infolist()
        if len(entries) > 200 or sum(entry.file_size for entry in entries) > 12 * 1024 * 1024:
            raise ValueError('The workbook is too large or contains too many items.')
        names = set(book.namelist())
        if 'xl/workbook.xml' not in names or 'xl/_rels/workbook.xml.rels' not in names:
            raise ValueError('This file is not a valid Excel workbook.')
        workbook = ET.fromstring(book.read('xl/workbook.xml'))
        first_sheet = workbook.find(f'{MAIN}sheets/{MAIN}sheet')
        if first_sheet is None:
            raise ValueError('The workbook does not contain a worksheet.')
        relation_id = first_sheet.attrib.get(f'{REL}id')
        relations = ET.fromstring(book.read('xl/_rels/workbook.xml.rels'))
        target = next((item.attrib.get('Target') for item in relations.findall(f'{PKG_REL}Relationship') if item.attrib.get('Id') == relation_id), None)
        if not target or target.startswith('/') or '..' in target.split('/'):
            raise ValueError('The first worksheet path is invalid.')
        sheet_path = posixpath.normpath(posixpath.join('xl', target))
        if sheet_path not in names:
            raise ValueError('The first worksheet is missing.')
        shared = []
        if 'xl/sharedStrings.xml' in names:
            root = ET.fromstring(book.read('xl/sharedStrings.xml'))
            for item in root.findall(f'{MAIN}si'):
                shared.append(''.join(part.text or '' for part in item.iter(f'{MAIN}t')))

        sheet = ET.fromstring(book.read(sheet_path))
        rows = []
        for row in sheet.findall(f'.//{MAIN}sheetData/{MAIN}row'):
            physical = int(row.attrib.get('r', len(rows) + 1))
            values = []
            for cell in row.findall(f'{MAIN}c'):
                if cell.find(f'{MAIN}f') is not None:
                    raise ValueError(f'Formula cells are not allowed (row {physical}).')
                index = column_index(cell.attrib.get('r'))
                while len(values) <= index:
                    values.append('')
                kind = cell.attrib.get('t')
                if kind == 'inlineStr':
                    value = ''.join(part.text or '' for part in cell.iter(f'{MAIN}t'))
                else:
                    node = cell.find(f'{MAIN}v')
                    value = node.text if node is not None and node.text is not None else ''
                    if kind == 's' and value:
                        value = shared[int(value)]
                values[index] = str(value)
            if any(value.strip() for value in values):
                rows.append({'row': physical, 'values': values})
        return rows


def xml(tag, attrs=None, text=None):
    element = ET.Element(tag, attrs or {})
    if text is not None:
        element.text = str(text)
    return element


def excel_column(index):
    output = ''
    index += 1
    while index:
        index, remainder = divmod(index - 1, 26)
        output = chr(65 + remainder) + output
    return output


def make_template():
    instructions = [
        ['Bulk user upload template'],
        ['Required: name, email, role. Allowed roles: student, admin, member, super_admin.'],
        ['Leave serial_no blank to generate it for admin/member. Students and super_admins must leave it blank.'],
        ['Only super_admin may import admin or super_admin accounts. Set referred_by_serial_no only for an explicitly attributed student.'],
        ['The server assigns the configured temporary password. Imported users must change it at first sign-in.'],
        [],
        ['name', 'email', 'role', 'serial_no', 'referred_by_serial_no', 'group', 'region'],
        ['Sample Student', 'student@example.test', 'student', '', '', '', ''],
        ['Sample Member', 'member@example.test', 'member', '', '', 'MDM', 'North'],
        ['Sample Admin', 'admin@example.test', 'admin', '', '', '', ''],
        ['Sample Super Admin', 'super-admin@example.test', 'super_admin', '', '', '', ''],
    ]
    sheet = ET.Element(f'{MAIN}worksheet')
    data = ET.SubElement(sheet, f'{MAIN}sheetData')
    for row_number, values in enumerate(instructions, 1):
        row = ET.SubElement(data, f'{MAIN}row', {'r': str(row_number)})
        for column, value in enumerate(values):
            if value == '':
                continue
            cell = ET.SubElement(row, f'{MAIN}c', {'r': f'{excel_column(column)}{row_number}', 't': 'inlineStr'})
            inline = ET.SubElement(cell, f'{MAIN}is')
            ET.SubElement(inline, f'{MAIN}t').text = str(value)
    content_types = ET.Element(f'{CT}Types')
    ET.SubElement(content_types, f'{CT}Default', {'Extension': 'rels', 'ContentType': 'application/vnd.openxmlformats-package.relationships+xml'})
    ET.SubElement(content_types, f'{CT}Default', {'Extension': 'xml', 'ContentType': 'application/xml'})
    ET.SubElement(content_types, f'{CT}Override', {'PartName': '/xl/workbook.xml', 'ContentType': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'})
    ET.SubElement(content_types, f'{CT}Override', {'PartName': '/xl/worksheets/sheet1.xml', 'ContentType': 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml'})
    workbook = ET.Element(f'{MAIN}workbook')
    sheets = ET.SubElement(workbook, f'{MAIN}sheets')
    ET.SubElement(sheets, f'{MAIN}sheet', {'name': 'Bulk users', 'sheetId': '1', f'{REL}id': 'rId1'})
    root_rels = ET.Element(f'{PKG_REL}Relationships')
    ET.SubElement(root_rels, f'{PKG_REL}Relationship', {'Id': 'rId1', 'Type': 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'Target': 'xl/workbook.xml'})
    workbook_rels = ET.Element(f'{PKG_REL}Relationships')
    ET.SubElement(workbook_rels, f'{PKG_REL}Relationship', {'Id': 'rId1', 'Type': 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet', 'Target': 'worksheets/sheet1.xml'})
    content = BytesIO()
    with zipfile.ZipFile(content, 'w', zipfile.ZIP_DEFLATED) as output:
        output.writestr('[Content_Types].xml', ET.tostring(content_types, encoding='utf-8', xml_declaration=True))
        output.writestr('_rels/.rels', ET.tostring(root_rels, encoding='utf-8', xml_declaration=True))
        output.writestr('xl/workbook.xml', ET.tostring(workbook, encoding='utf-8', xml_declaration=True))
        output.writestr('xl/_rels/workbook.xml.rels', ET.tostring(workbook_rels, encoding='utf-8', xml_declaration=True))
        output.writestr('xl/worksheets/sheet1.xml', ET.tostring(sheet, encoding='utf-8', xml_declaration=True))
    return content.getvalue()


if __name__ == '__main__':
    try:
        if sys.argv[1] == '--template':
            sys.stdout.buffer.write(make_template())
        else:
            print(json.dumps(parse(sys.argv[1]), ensure_ascii=False))
    except Exception as error:
        print(json.dumps({'error': str(error)}))
        sys.exit(2)
