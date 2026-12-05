# Call a suspended course locked with no locked program entry.
s/\x27locked\x27 => \$state === self::RELATIONSHIP_SUSPENDED && \$anylocked,/\x27locked\x27 => \$state === self::RELATIONSHIP_SUSPENDED,/;
