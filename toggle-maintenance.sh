#!/bin/bash

# Toggle Maintenance Mode
# This script switches between normal and maintenance mode by swapping .htaccess files

cd "$(dirname "$0")/public" || exit 1

if [ -f .htaccess.maintenance ]; then
    # Activate maintenance mode
    if [ -f .htaccess ]; then
        mv .htaccess .htaccess.normal
    fi
    mv .htaccess.maintenance .htaccess
    echo "✅ Maintenance mode ACTIVATED"
    echo "   All visitors will see the maintenance page"
elif [ -f .htaccess.normal ]; then
    # Deactivate maintenance mode
    if [ -f .htaccess ]; then
        mv .htaccess .htaccess.maintenance
    fi
    mv .htaccess.normal .htaccess
    echo "✅ Maintenance mode DEACTIVATED"
    echo "   Site is back online"
else
    echo "❌ Error: Could not find .htaccess.maintenance or .htaccess.normal"
    echo "   Make sure both files exist in the public/ directory"
    exit 1
fi

