<fieldset style="border:0;padding:0;margin:16px 0 0;min-width:0">
<legend><strong>Свидетельство о рождении ребёнка</strong></legend>
<div class="grid">
<div><label for="child_birth_at">Дата рождения ребёнка</label><input id="child_birth_at" name="child_birth_at" type="date" required autocomplete="off"></div>
<div><label for="child_series">Серия свидетельства</label><input id="child_series" name="child_series" maxlength="50" required autocomplete="off" spellcheck="false" placeholder="II-АБ"></div>
<div><label for="child_number">Номер свидетельства (6 цифр)</label><input id="child_number" name="child_number" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off"></div>
</div>
</fieldset>
<fieldset style="border:0;padding:0;margin:16px 0 0;min-width:0">
<legend><strong>Паспорт РФ представителя</strong></legend>
<div class="grid">
<div><label for="relationship">Кем приходится ребёнку</label><select id="relationship" name="relationship" required><option value="">Выберите</option>@if(\App\Services\PatientRepresentativeVerification::parentalPilotEnabled())<option value="parent">Родитель</option>@else<option value="mother">Мать</option><option value="father">Отец</option>@endif@if(\App\Services\PatientRepresentativeVerification::guardianshipEnabled())<option value="guardian">Опекун</option><option value="trustee">Попечитель</option>@endif</select></div>
<div><label for="parent_birth_at">Дата рождения представителя</label><input id="parent_birth_at" name="parent_birth_at" type="date" required autocomplete="off"></div>
<div><label for="parent_series">Серия паспорта (4 цифры)</label><input id="parent_series" name="parent_series" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" required autocomplete="off"></div>
<div><label for="parent_number">Номер паспорта (6 цифр)</label><input id="parent_number" name="parent_number" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="off"></div>
</div>
</fieldset>

@if(\App\Services\PatientRepresentativeVerification::guardianshipEnabled())
<fieldset style="border:0;padding:0;margin:16px 0 0;min-width:0">
<legend><strong>Документ органа опеки</strong></legend>
<p class="muted">Только для опекуна или попечителя. В остальных случаях оставьте поля пустыми. Серия — только если указана в документе; номер, орган и дата обязательны для опеки/попечительства.</p>
<div class="grid">
<div><label for="authority_series">Серия (если есть)</label><input id="authority_series" name="authority_series" maxlength="50" autocomplete="off" spellcheck="false"></div>
<div><label for="authority_number">Номер документа</label><input id="authority_number" name="authority_number" maxlength="100" autocomplete="off" spellcheck="false"></div>
<div><label for="authority_issued_by">Орган, выдавший документ</label><input id="authority_issued_by" name="authority_issued_by" maxlength="500" autocomplete="off"></div>
<div><label for="authority_issued_at">Дата выдачи</label><input id="authority_issued_at" name="authority_issued_at" type="date" autocomplete="off"></div>
</div>
</fieldset>
@endif
