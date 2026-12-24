-- Base des tests (php bin/phpunit dans le conteneur), créée au premier démarrage.
CREATE DATABASE IF NOT EXISTS germ_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON germ_test.* TO 'germ'@'%';
FLUSH PRIVILEGES;
