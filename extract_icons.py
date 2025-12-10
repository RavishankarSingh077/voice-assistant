import os
import re

icons = set()
for root, _, files in os.walk('.'):
    for name in files:
        if name.endswith(('.php', '.js')):
            path = os.path.join(root, name)
            try:
                with open(path, 'r', encoding='utf-8') as f:
                    text = f.read()
            except UnicodeDecodeError:
                with open(path, 'r', encoding='latin-1') as f:
                    text = f.read()
            icons.update(re.findall(r"data-feather=['\"]([a-z0-9\-]+)['\"]", text))

with open('tmp_feather_icons.txt', 'w', encoding='utf-8') as f:
    for icon in sorted(icons):
        f.write(icon + '\n')
