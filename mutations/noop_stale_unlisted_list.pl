# Ignore the unlisted ids when a call that changes nothing learns another request's write.
s/\n\s*if \(\n\s*self::\$unlistedids !== null\n\s*&& in_array\(\$categoryid, self::\$unlistedids, true\) !== \(\$state === self::STATE_UNLISTED\)\n\s*\) \{\n\s*return true;\n\s*\}//;
