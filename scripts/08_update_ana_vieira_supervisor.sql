-- =====================================================
-- Update Ana Vieira's supervisor to Tiago Teixeira
-- Ana Vieira (ID 12) -> Supervisor: Tiago Teixeira (ID 6)
-- =====================================================

UPDATE users 
SET supervisor_id = 6 
WHERE id = 12;

-- =====================================================
-- VERIFICATION
-- =====================================================
SELECT 
    u.id,
    u.name,
    s.name AS supervisor
FROM users u
LEFT JOIN users s ON u.supervisor_id = s.id
WHERE u.id = 12;


