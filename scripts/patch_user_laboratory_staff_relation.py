#!/usr/bin/env python3

from pathlib import Path
import argparse
import shutil

parser = argparse.ArgumentParser()
parser.add_argument("--root", default=".")
parser.add_argument("--apply", action="store_true")
args = parser.parse_args()

path = Path(args.root) / "app/Models/User.php"
content = path.read_text(encoding="utf-8")

if "function laboratoryStaff()" in content:
    print("[OK] User::laboratoryStaff() уже существует. Изменений нет.")
    raise SystemExit(0)

marker = (
    "    public function nurse(): HasOne\n"
    "    {\n"
    "        return $this->hasOne(Nurse::class);\n"
    "    }\n"
)

addition = marker + (
    "\n"
    "    /** Профессиональный профиль сотрудника лаборатории. */\n"
    "    public function laboratoryStaff(): HasOne\n"
    "    {\n"
    "        return $this->hasOne(LaboratoryStaff::class, 'user_id');\n"
    "    }\n"
)

if content.count(marker) != 1:
    print("[ERROR] Не найден однозначный блок User::nurse(). Файл не изменён.")
    raise SystemExit(1)

if not args.apply:
    print("[READY] app/Models/User.php — добавление laboratoryStaff()")
    print("Файл не изменён. Для применения добавьте --apply.")
    raise SystemExit(0)

backup = path.with_name(path.name + ".before-phase4-1.bak")
if not backup.exists():
    shutil.copy2(path, backup)

path.write_text(content.replace(marker, addition, 1), encoding="utf-8")
print("[APPLIED] User::laboratoryStaff() добавлен.")
print(f"[BACKUP] {backup}")
