-- La facture naît désormais avec la réservation. Les réservations déjà enregistrées (hors annulées) qui n'en ont pas
-- en reçoivent une, datée du jour de la réservation, échéance à 30 jours, numérotée à la suite dans l'ordre des dates.

INSERT INTO invoices (reference, reservation_id, invoiced_on, due_on, created_by, created_at)
SELECT CONCAT('FAC-', YEAR(r.reserved_on), '-', LPAD(
           COALESCE((SELECT MAX(CAST(SUBSTRING(i.reference, 10) AS UNSIGNED)) FROM invoices i WHERE i.reference LIKE CONCAT('FAC-', YEAR(r.reserved_on), '-%')), 0)
           + ROW_NUMBER() OVER (PARTITION BY YEAR(r.reserved_on) ORDER BY r.reserved_on, r.id), 4, '0')),
       r.id, r.reserved_on, DATE_ADD(r.reserved_on, INTERVAL 30 DAY), r.created_by, r.created_at
  FROM reservations r
 WHERE r.status <> 'cancelled' AND NOT EXISTS (SELECT 1 FROM invoices x WHERE x.reservation_id = r.id);
