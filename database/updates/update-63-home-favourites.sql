-- update-63-home-favourites (20 Dec 2026): each person picks and orders their own "My favourites" tiles on Home (zul).
-- Run once in phpMyAdmin on the rentaltrack database. Safe: adds one column, no data changed.
-- Empty (NULL) means the standard set: Rental, MOB, DEMOB, Service Call, Invoice, Schedule, Service.
ALTER TABLE staff ADD COLUMN home_favourites TEXT NULL;
