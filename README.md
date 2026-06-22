# 🥊 Tekken 8 Ultimate Counter
### Apache2 + PHP + SQLite — без Node.js, без внешних зависимостей

Счётчик очков для турниров Tekken 8 с общей базой данных.  
При подключении с любого устройства данные подгружаются автоматически если совпадают название комнаты и имена бойцов.

---

## 📁 Структура проекта

```
tekken/
├── index.html          ← Фронтенд (весь интерфейс)
├── .htaccess           ← Роутинг Apache (корневой)
├── api/
│   ├── index.php       ← Весь API + работа с SQLite
│   └── .htaccess       ← Роутинг папки api/
└── db/
    ├── .htaccess       ← Блокирует прямой доступ к БД из браузера
    └── tekken.sqlite   ← Создаётся автоматически при первом запросе
```

---

## ✅ Требования к серверу

| Компонент         | Версия / статус        |
|-------------------|------------------------|
| Apache2           | 2.4+                   |
| PHP               | 7.4+ (или 8.x)         |
| php-sqlite3       | установлен             |
| mod_rewrite       | включён                |
| AllowOverride All | в конфиге Apache       |

---

## ⚡ Установка

### 1. Скопировать файлы на сервер

```bash
cp -r tekken/ /var/www/html/tekken
```

### 2. Дать Apache права на запись в папку db/

```bash
chown -R www-data:www-data /var/www/html/tekken/db
chmod 755 /var/www/html/tekken/db
```

### 3. Включить mod_rewrite

```bash
a2enmod rewrite
systemctl restart apache2
```

### 4. Разрешить .htaccess в конфиге Apache

Открыть файл конфига сайта:
```bash
nano /etc/apache2/sites-available/000-default.conf
```

Добавить или убедиться что есть блок:
```apache
<Directory /var/www/html/tekken>
    AllowOverride All
    Require all granted
</Directory>
```

Применить:
```bash
systemctl reload apache2
```

### 5. Установить php-sqlite3 (если ещё не установлен)

```bash
# Debian / Ubuntu
apt install php-sqlite3

# CentOS / RHEL / AlmaLinux
yum install php-pdo php-sqlite

systemctl restart apache2
```

---

## 📄 Содержимое .htaccess файлов

### tekken/.htaccess

```apache
Options -Indexes
RewriteEngine On

# Защита БД
<FilesMatch "\.sqlite$">
    Order deny,allow
    Deny from all
</FilesMatch>

# Статические файлы — отдаём напрямую
RewriteCond %{REQUEST_FILENAME} -f
RewriteRule ^ - [L]

# /api/* → api/index.php, передаём PATH_INFO
RewriteRule ^api/(.*)$ api/index.php/$1 [L,QSA]

# Всё остальное → index.html
RewriteRule ^ index.html [L]
```

### tekken/api/.htaccess

```apache
RewriteEngine On
RewriteRule ^ index.php [L,QSA]
```

### tekken/db/.htaccess

```apache
Order deny,allow
Deny from all
```

---

## 🌐 Использование

Открыть в браузере с любого устройства в сети:
```
http://[IP_сервера]/tekken/
```

Или сразу перейти в конкретную комнату:
```
http://[IP_сервера]/tekken/?room=pool_a
```

При совпадении названия комнаты — имена последних бойцов подставляются автоматически, данные синхронизируются со всех устройств в реальном времени.

---

## 🎮 Как пользоваться

| Действие | Результат |
|----------|-----------|
| **Левый клик** по половине экрана | +1 очко бойцу |
| **Правый клик** по половине экрана | −1 очко (не ниже 0) |
| **Долгое нажатие** (мобиль, 600 мс) | −1 очко |
| Кнопка **СОХРАНИТЬ МАТЧ** | Записать результат в БД и обнулить счёт |
| Кнопка **СТАТИСТИКА** | Открыть таблицу лидеров и историю матчей |
| Кнопка **СМЕНИТЬ КОМНАТУ** | Вернуться к экрану настройки |
| Кнопка **CSV** | Скачать историю комнаты в Excel-совместимый файл |

---

## 🔌 API Endpoints

| Метод    | URL                       | Описание                        |
|----------|---------------------------|---------------------------------|
| `GET`    | `/api/rooms`              | Список всех комнат              |
| `GET`    | `/api/room/{id}`          | История матчей комнаты (DESC)   |
| `GET`    | `/api/room/{id}/stats`    | Винрейты всех бойцов комнаты    |
| `GET`    | `/api/room/{id}/csv`      | Скачать CSV файл                |
| `POST`   | `/api/match`              | Сохранить матч                  |
| `DELETE` | `/api/room/{id}`          | Удалить всю историю комнаты     |

### Пример POST /api/match

```json
{
  "room_id":  "pool_a",
  "p1":       "Kazuya",
  "p2":       "Jin",
  "score_p1": 3,
  "score_p2": 1,
  "winner":   "Kazuya"
}
```

---

## 🗄️ База данных

SQLite файл `db/tekken.sqlite` создаётся автоматически при первом обращении.

### Структура таблицы matches

```sql
CREATE TABLE matches (
    id        INTEGER PRIMARY KEY AUTOINCREMENT,
    room_id   TEXT,        -- название комнаты
    p1        TEXT,        -- имя левого бойца
    p2        TEXT,        -- имя правого бойца
    score_p1  INTEGER,     -- счёт левого
    score_p2  INTEGER,     -- счёт правого
    winner    TEXT,        -- победитель или 'Ничья'
    played_at TEXT         -- дата и время (localtime)
);
```

### Бекап

```bash
cp /var/www/html/tekken/db/tekken.sqlite ~/tekken_backup_$(date +%Y%m%d).sqlite
```

### Просмотр через SQLite CLI

```bash
sqlite3 /var/www/html/tekken/db/tekken.sqlite
> SELECT * FROM matches ORDER BY id DESC LIMIT 10;
> .quit
```

---

## 🔧 Диагностика проблем

### Ошибка "Unexpected token '<'" (HTML вместо JSON)
Apache не перенаправляет запросы в `api/index.php`. Проверьте:
```bash
# mod_rewrite включён?
apache2ctl -M | grep rewrite

# AllowOverride стоит?
grep -r "AllowOverride" /etc/apache2/sites-enabled/

# .htaccess читается?
cat /var/www/html/tekken/.htaccess
```

### Ошибка прав доступа к БД
```bash
chown -R www-data:www-data /var/www/html/tekken/db
chmod 755 /var/www/html/tekken/db
chmod 644 /var/www/html/tekken/db/tekken.sqlite  # если файл уже создан
```

### Отладочный режим API
В файле `api/index.php` найдите строку:
```php
// ok(['debug' => true, 'method' => $method, 'path' => $path, 'parts' => $parts]);
```
Раскомментируйте её (уберите `//`) и откройте в браузере:
```
http://[сервер]/tekken/api/rooms
```
Увидите что именно PHP получает от Apache. После отладки верните `//` обратно.

### php-sqlite3 не установлен
```bash
php -m | grep sqlite
# Если пусто:
apt install php-sqlite3 && systemctl restart apache2
```

---

## 📦 Обновление

Для обновления достаточно заменить файлы `index.html` и `api/index.php` — база данных не затрагивается.

```bash
cp index.html     /var/www/html/tekken/index.html
cp api/index.php  /var/www/html/tekken/api/index.php
```
