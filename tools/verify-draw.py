#!/usr/bin/env python3
"""Re-check a CyberTech Vaults draw from the published results.

Usage: python3 verify-draw.py <seed> <seed_hash> <competition_id> <entries.csv>
Download entries.csv from the ENTRY LIST button on /results.
"""
import csv, hashlib, hmac, sys

seed, seed_hash, comp_id, path = sys.argv[1:5]
if hashlib.sha256(seed.encode()).hexdigest() != seed_hash.lower():
    sys.exit('Seed does not match the fingerprint published before the draw.')
with open(path, newline='') as f:
    numbers = [int(r['ticket_number']) for r in csv.DictReader(f)]
digest = hmac.new(seed.encode(), comp_id.encode(), hashlib.sha256).hexdigest()
index = int(digest[:12], 16) % len(numbers)
print(f'Fingerprint OK. {len(numbers)} valid entries. Winning index {index} = ticket #{numbers[index]:04d}')
