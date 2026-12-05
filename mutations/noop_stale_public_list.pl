# Ignore the public ids when a call that changes nothing learns another request's write.
s/return self::\$publicids !== null\n\s*&& in_array\(\$categoryid, self::\$publicids, true\) !== \(\$state === self::STATE_PUBLIC\);/return false;/;
