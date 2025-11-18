/**
 * Color Migration Script (Optional)
 *
 * This script helps find and migrate legacy colors to semantic colors.
 *
 * USAGE:
 * node scripts/migrate-colors.js
 *
 * The script will:
 * 1. List all files that use legacy colors
 * 2. Show usage statistics
 * 3. (Optional) Create a migration report
 */

import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Legacy classes that have NOT been migrated yet
const legacyColors = [
    'lf-blue',
    'lf-orange',
    'lf-light-blue',
];

// Mapping to semantic colors
const semanticMap = {
    'lf-blue': 'primary',
    'lf-orange': 'accent',
    'lf-light-blue': 'primary-light',
};

function findFiles(dir, fileList = []) {
    const files = fs.readdirSync(dir);

    files.forEach(file => {
        const filePath = path.join(dir, file);
        const stat = fs.statSync(filePath);

        if (stat.isDirectory() && !filePath.includes('node_modules')) {
            findFiles(filePath, fileList);
        } else if (file.endsWith('.jsx') || file.endsWith('.js')) {
            fileList.push(filePath);
        }
    });

    return fileList;
}

function analyzeFile(filePath) {
    const content = fs.readFileSync(filePath, 'utf8');
    const results = [];

    legacyColors.forEach(color => {
        const regex = new RegExp(`\\b${color}\\b`, 'g');
        const matches = content.match(regex);

        if (matches) {
            results.push({
                color,
                count: matches.length,
                semantic: semanticMap[color],
            });
        }
    });

    return results.length > 0 ? { file: filePath, colors: results } : null;
}

// Run analysis
console.log('🔍 Analyzing files...\n');

const jsFiles = findFiles(path.join(__dirname, '../resources/js'));
const results = [];

jsFiles.forEach(file => {
    const analysis = analyzeFile(file);
    if (analysis) {
        results.push(analysis);
    }
});

// Statistics
const stats = {};
legacyColors.forEach(color => {
    stats[color] = 0;
});

results.forEach(result => {
    result.colors.forEach(({ color, count }) => {
        stats[color] += count;
    });
});

// Report
console.log('📊 Legacy Color Usage Statistics:\n');
Object.entries(stats)
    .filter(([_, count]) => count > 0)
    .sort(([_, a], [__, b]) => b - a)
    .forEach(([color, count]) => {
        console.log(`  ${color.padEnd(20)} → ${semanticMap[color].padEnd(20)} (${count} occurrences)`);
    });

console.log(`\n📁 Total files with legacy colors: ${results.length}`);
console.log(`📄 Total files analyzed: ${jsFiles.length}\n`);

// Top 10 files with most legacy colors
console.log('🔝 Top 10 files with most legacy colors:\n');
results
    .map(r => ({
        file: r.file.replace(path.join(__dirname, '../'), ''),
        total: r.colors.reduce((sum, c) => sum + c.count, 0),
    }))
    .sort((a, b) => b.total - a.total)
    .slice(0, 10)
    .forEach((r, i) => {
        console.log(`  ${i + 1}. ${r.file} (${r.total} occurrences)`);
    });

console.log('\n💡 Tip: Use semantic colors in new code to facilitate future rebrandings!');
console.log('📊 Already migrated classes: lf-red, lf-blue-soft, lf-light-gray, lf-orange-light,');
console.log('   lf-background-blue, lf-blue-hover, lf-white, lf-yellow, lf-black,');
console.log('   lf-gray, lf-green\n');
