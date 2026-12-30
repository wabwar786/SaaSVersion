-- Q1: kab, kis business mein, kis mode se Import hua
SELECT i.created_at, t.name AS import_into, i.rows_inserted, i.rows_updated, i.rows_skipped, i.file_name, i.created_by
FROM admin_imports i JOIN tenants t ON t.id=i.tenant_id ORDER BY i.created_at DESC LIMIT 20;
-- Q2: har business ka asal data (users / menu / orders)
SELECT t.name,
 (SELECT COUNT(*) FROM users u WHERE u.tenant_id=t.id AND u.deleted_at IS NULL) users,
 (SELECT COUNT(*) FROM menu_items m WHERE m.tenant_id=t.id AND m.deleted_at IS NULL) menu,
 (SELECT COUNT(*) FROM orders o WHERE o.tenant_id=t.id) orders
FROM tenants t ORDER BY t.name;
-- Q3: bill ek business ka, magar us ka item doosre business ke naam (data shift ho gaya)
SELECT tb.name AS bill_business, tm.name AS item_now_belongs_to, COUNT(DISTINCT m.id) items, COUNT(*) bill_lines
FROM order_items oi JOIN orders o ON o.id=oi.order_id JOIN menu_items m ON m.id=oi.menu_item_id
JOIN tenants tb ON tb.id=o.tenant_id JOIN tenants tm ON tm.id=m.tenant_id
WHERE m.tenant_id<>o.tenant_id GROUP BY tb.name, tm.name;
-- Q4: bills jin ka cashier (user) ab doosre business ka hai
SELECT tb.name AS bill_business, tu.name AS user_now_belongs_to, u.full_name, COUNT(*) bills
FROM orders o JOIN users u ON u.id=o.created_by_user_id
JOIN tenants tb ON tb.id=o.tenant_id JOIN tenants tu ON tu.id=u.tenant_id
WHERE u.tenant_id<>o.tenant_id GROUP BY tb.name, tu.name, u.full_name;
