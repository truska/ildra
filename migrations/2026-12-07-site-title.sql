-- Shared site name supplies the organisation name in public HTML title tags.
-- Accept both the former name and the previous correction without the acronym.
UPDATE site_settings
SET setting_value = 'Irish Long Distance Riding Association [ILDRA]', updated_at = NOW()
WHERE setting_key = 'hero_title'
  AND TRIM(setting_value) IN (
      'Endurance Riding Ireland',
      'Irish Long Distance Riding Association'
  );
