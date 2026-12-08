-- WellGen booking system: starting data (clinics, providers, opening hours)
-- Made from src/data/site.ts and src/data/providers.ts. Run after schema.sql:
--   mysql -u root wellgen_booking < seed.sql
-- Hours: 30-minute slots, 9:00 to 4:00, Monday to Friday, at every clinic. Change them later in the admin panel.

SET NAMES utf8mb4;

INSERT INTO clinics (slug, name, address, phone, email) VALUES
  ('thr-dallas', 'THR Dallas', '8220 Walnut Hill Ln, Ste 600, Dallas, TX 75231', '(214) 238-3074', 'THR@wellgen-health.com'),
  ('care-express', 'Care Express', '6909 Lake June Rd, Dallas, TX 75217', '(214) 391-1900', 'CareExpress@wellgen-health.com'),
  ('mesquite', 'Mesquite', '1010 N Bryan-Belt Line Rd, Mesquite, TX 75149', '(469) 445-0802', 'Mesquite@wellgen-health.com'),
  ('arlington', 'Arlington', '701 Highlander Blvd, Suite 260, Arlington, TX 76015', '(682) 284-0961', 'Arlington@wellgen-health.com'),
  ('greenville', 'Greenville', '3900 Joe Ramsey Blvd E, Bldg 7, Greenville, TX 75401', '(903) 259-6074', 'Greenville@wellgen-health.com'),
  ('canton', 'Canton', '400 E State Hwy 243, Ste 21, Canton, TX 75103', '(903) 213-2957', 'Canton@wellgen-health.com');

-- Providers with a clinic. Not bookable online yet (no clinic on the website): Veronica Daniels
INSERT INTO providers (slug, name, credentials, clinic_id) VALUES
  ('dr-jamal-lone-md', 'Dr. Jamal Lone', 'MD', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('imran-a-memon-md', 'Dr. Imran A. Memon', 'MD', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('dr-mohammad-humayun-kabir-md', 'Dr. Mohammad Humayun Kabir', 'MD', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('dr-shamail-mahmood-md', 'Dr. Shamail Mahmood', 'MD', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('lilian-mabiru-np', 'Lilian Mabiru', 'NP', (SELECT id FROM clinics WHERE slug = 'mesquite')),
  ('calandra-wheeler-msn-aprn-agnp-c', 'Calandra Wheeler', 'MSN, APRN, AGNP-C', (SELECT id FROM clinics WHERE slug = 'mesquite')),
  ('lauren-finney-np', 'Lauren Finney', 'NP', (SELECT id FROM clinics WHERE slug = 'greenville')),
  ('arianna-pacheco-msn-aprn-fnp-c', 'Arianna Pacheco', 'MSN, APRN, FNP-C', (SELECT id FROM clinics WHERE slug = 'greenville')),
  ('erica-denyse-duncan-aprn-agacnp-bc', 'Erica Denyse Duncan', 'APRN, AGACNP-BC', (SELECT id FROM clinics WHERE slug = 'arlington')),
  ('funmi-oyetola-msn-aprn-fnp-c', 'Funmi Oyetola', 'MSN, APRN, FNP-C', (SELECT id FROM clinics WHERE slug = 'arlington')),
  ('juan-narvaez-gonzalez-aprn', 'Juan Narvaez Gonzalez', 'APRN', (SELECT id FROM clinics WHERE slug = 'care-express')),
  ('carrie-sue-pedersen-msn-fnp-c', 'Carrie Sue Pedersen', 'MSN, FNP-C', (SELECT id FROM clinics WHERE slug = 'canton')),
  ('abigail-a-buliga-pa-c', 'Abigail A. Buliga', 'PA-C', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('elizabeth-golden-pa-c', 'Elizabeth Golden', 'PA-C', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('lizzie-wert-agacnp-bc', 'Lizzie Wert', 'AGACNP-BC', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('kendra-knatt-aprn-fnp-c', 'Kendra Knatt', 'APRN, FNP-C', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('keshia-sanders-fnp-c', 'Keshia Sanders', 'FNP-C', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('metasebiya-dewele-fnp-bc', 'Metasebiya Dewele', 'FNP-BC', (SELECT id FROM clinics WHERE slug = 'thr-dallas')),
  ('rekha-venkataiah-fnp-bc', 'Rekha Venkataiah', 'FNP-BC', (SELECT id FROM clinics WHERE slug = 'thr-dallas'));

-- Monday (1) to Friday (5), 9:00 to 16:00, for every clinic
INSERT INTO working_hours (clinic_id, weekday, open_time, close_time)
SELECT c.id, d.n, '09:00:00', '16:00:00'
FROM clinics c
CROSS JOIN (SELECT 1 AS n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) d;
