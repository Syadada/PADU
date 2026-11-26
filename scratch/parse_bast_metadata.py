#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PADU v2.0 Enterprise - BAST Metadata Parser Compatibility Bridge
File: scratch/parse_bast_metadata.py

Jembatan kompatibilitas ke engine universal baru: scratch/metadata_trainer.py
"""

import sys
import os
import json

# Tambahkan direktori scratch ke sys.path
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from metadata_trainer import train_from_codebook, load_registry, sync_to_active_rules

def parse_bast(filepath):
    res = train_from_codebook(filepath)
    # Kembalikan isi active_rules.json untuk kompatibilitas
    active_rules_file = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'storage', 'app', 'bast_metadata', 'active_rules.json')
    if os.path.exists(active_rules_file):
        with open(active_rules_file, 'r', encoding='utf-8') as f:
            return json.load(f)
    return res

if __name__ == '__main__':
    target = sys.argv[1] if len(sys.argv) > 1 else 'storage/app/bast_metadata/Versi_3_2026_Lampiran_BAST_Metadata_DTSEN.xlsx'
    v_note = sys.argv[2] if len(sys.argv) > 2 else None
    res = train_from_codebook(target, v_note)
    print("Version:", res.get('version'))
    print("Title:", res.get('title'))
    print(f"Total Variables: {res.get('total_variables')}, Newly Learned: {res.get('newly_learned_count')}, Updated: {res.get('updated_count')}")
    print("Saved to storage/app/bast_metadata/active_rules.json successfully!")
