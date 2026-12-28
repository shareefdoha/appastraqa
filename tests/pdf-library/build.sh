#!/usr/bin/env bash
# Rebuild assets/vendor/html2pdf.bundle.min.js from the exact versions in package-lock.json.
# The official html2pdf.js bundle carries older copies of jsPDF and DOMPurify with known
# security warnings, so the app uses this build. To upgrade: change the versions in
# package.json, run "npm install --ignore-scripts" and "npm audit" here, run this script,
# then compare quotation PDFs before and after.
set -euo pipefail
cd "$(dirname "$0")"
npm ci --ignore-scripts --no-audit --no-fund
OUT=../../assets/vendor/html2pdf.bundle.min.js
V() { node -p "require('./node_modules/$1/package.json').version"; }
node node_modules/esbuild/bin/esbuild entry.js --bundle --minify --format=iife --platform=browser --target=es2019 \
  --legal-comments=external --outfile="$OUT" \
  --banner:js="/*! KNZ build: html2pdf.js $(V html2pdf.js), jsPDF $(V jspdf), html2canvas $(V html2canvas), DOMPurify $(V dompurify). See tests/pdf-library/build.sh. Licences: html2pdf.bundle.min.js.LICENSE.txt */"
mv "$OUT.LEGAL.txt" "$OUT.LICENSE.txt"
ls -l "$OUT" "$OUT.LICENSE.txt"
