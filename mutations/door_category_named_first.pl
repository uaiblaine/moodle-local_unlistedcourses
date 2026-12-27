# Name the category in the page heading before the check that refuses an unlisted one.
s/(category_access::require_discoverable\(\$id, category_discoverability::CAPABILITY_MANAGE\);\n)(.*?)(\$PAGE->set_heading\(\$category->get_formatted_name\(\)\);\n)/$3$1$2/s;
