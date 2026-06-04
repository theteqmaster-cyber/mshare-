#!/bin/bash
DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
cd "$DIR"

# Check if server is already running on port 8000
if lsof -Pi :8000 -sTCP:LISTEN -t >/dev/null ; then
    echo "Server already running on port 8000"
else
    # Start PHP server in the background
    php -S 0.0.0.0:8000 > server.log 2>&1 &
    echo "Started MShare server on port 8000"
fi

# Try to open the browser
if command -v xdg-open > /dev/null; then
    xdg-open "http://localhost:8000"
else
    echo "Please open http://localhost:8000 in your browser"
fi
