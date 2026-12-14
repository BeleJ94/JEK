-- Nom d'utilisateur (ex. « cluca ») : se connecter avec lui ou avec l'e-mail. L'e-mail devient facultatif ;
-- chaque compte garde au moins l'un des deux (vérifié par UserService).
ALTER TABLE users ADD COLUMN username VARCHAR(60) NULL AFTER id;
ALTER TABLE users ADD UNIQUE KEY uq_users_username (username);
ALTER TABLE users MODIFY email VARCHAR(190) NULL;
