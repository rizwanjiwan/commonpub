-- These accounts and tables exist only inside the disposable logger test server.
-- X509 requires a client certificate signed by the synthetic CA trusted by MySQL.
CREATE DATABASE commonpub_logger_test CHARACTER SET utf8mb4;
CREATE USER 'logger_tls'@'%' IDENTIFIED BY 'synthetic-logger-password' REQUIRE X509;
CREATE USER 'logger_plain'@'%' IDENTIFIED BY 'synthetic-logger-password' REQUIRE NONE;
GRANT ALL ON commonpub_logger_test.* TO 'logger_tls'@'%';
GRANT ALL ON commonpub_logger_test.* TO 'logger_plain'@'%';
