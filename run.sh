#!/bin/bash
# Launch mshare revamped with virtual environment
DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
cd "$DIR"
./.venv/bin/python3 mshare.py
