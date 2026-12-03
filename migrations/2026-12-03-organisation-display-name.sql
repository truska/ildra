-- Replace the former public organisation name; retain historical email records.
UPDATE site_settings
SET setting_value = 'Irish Long Distance Riding Association', updated_at = NOW()
WHERE setting_key IN ('hero_title', 'home_heading_text')
  AND setting_value LIKE '%Endurance Riding Ireland%';

UPDATE company_socials
SET label = 'Irish Long Distance Riding Association'
WHERE label LIKE '%Endurance Riding Ireland%';
