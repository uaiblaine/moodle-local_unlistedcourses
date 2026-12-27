# Add the category menu's entry first and ask the capability after.
s/(    if \(!has_capability\(category_discoverability::CAPABILITY_MANAGE, \$context\)\) \{\n        return;\n    \}\n)(.*?\n    \);\n)/$2$1/s;
