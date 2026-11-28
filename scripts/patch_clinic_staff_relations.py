#!/usr/bin/env python3

from pathlib import Path
import argparse
import shutil
import re

parser = argparse.ArgumentParser()
parser.add_argument("--root", default=".")
parser.add_argument("--apply", action="store_true")
args = parser.parse_args()

path = Path(args.root) / "app/Models/Clinic.php"
content = path.read_text(encoding="utf-8")

if "function laboratories()" in content and "function nurses()" in content:
    print("[OK] Clinic staff relations уже существуют. Изменений нет.")
    raise SystemExit(0)

marker = (
    "    public function doctorInvitations(): HasMany\n"
    "    {\n"
    "        return $this->hasMany(ClinicDoctorInvitation::class, 'clinic_id');\n"
    "    }\n"
)

addition = marker + (
    "\n"
    "    /** Связи медсестёр с этой клиникой. */\n"
    "    public function nurseLinks(): HasMany\n"
    "    {\n"
    "        return $this->hasMany(ClinicNurse::class, 'clinic_id');\n"
    "    }\n"
    "\n"
    "    public function nurses(): BelongsToMany\n"
    "    {\n"
    "        return $this->belongsToMany(Nurse::class, 'clinic_nurses', 'clinic_id', 'nurse_id')\n"
    "            ->using(ClinicNurse::class)\n"
    "            ->withPivot(['id', 'status', 'is_primary', 'position_title', 'employment_type', 'started_at', 'ended_at', 'created_by_user_id', 'accepted_at', 'source'])\n"
    "            ->withTimestamps();\n"
    "    }\n"
    "\n"
    "    public function nurseInvitations(): HasMany\n"
    "    {\n"
    "        return $this->hasMany(ClinicNurseInvitation::class, 'clinic_id');\n"
    "    }\n"
    "\n"
    "    public function laboratories(): HasMany\n"
    "    {\n"
    "        return $this->hasMany(Laboratory::class, 'clinic_id');\n"
    "    }\n"
)

if content.count(marker) != 1:
    print("[ERROR] Не найден однозначный блок doctorInvitations(). Файл не изменён.")
    raise SystemExit(1)

if "use Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany;" not in content:
    has_many_import = "use Illuminate\\Database\\Eloquent\\Relations\\HasMany;"
    if has_many_import in content:
        content = content.replace(
            has_many_import,
            has_many_import + "\nuse Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany;",
            1
        )
    else:
        namespace_line = "namespace App\\Models;\n"
        if namespace_line not in content:
            print("[ERROR] Не найден namespace App\\Models. Файл не изменён.")
            raise SystemExit(1)
        content = content.replace(
            namespace_line,
            namespace_line + "\nuse Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany;\n",
            1
        )

if not args.apply:
    print("[READY] app/Models/Clinic.php — nurseLinks(), nurses(), nurseInvitations(), laboratories()")
    print("Файл не изменён. Для применения добавьте --apply.")
    raise SystemExit(0)

backup = path.with_name(path.name + ".before-phase4-1.bak")
if not backup.exists():
    shutil.copy2(path, backup)

path.write_text(content.replace(marker, addition, 1), encoding="utf-8")
print("[APPLIED] Связи Clinic с медсёстрами и лабораториями добавлены.")
print(f"[BACKUP] {backup}")
