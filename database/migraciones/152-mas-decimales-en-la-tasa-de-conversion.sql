-- La tasa de conversion de Moneda admite hasta 8 decimales: con 2, una tasa
-- como 0,0012 quedaba en 0,00. Los valores ya guardados no cambian.
ALTER TABLE xplaya_moneda MODIFY COLUMN tasa_conversion DECIMAL(18,8) NULL;
