# WP Chat Bot 🗨️

**Versión:** 3.3.1  
**Requiere:** WordPress 5.9+ · PHP 7.2+ · MySQL 5.7+ / MariaDB 10.2+  
**Licencia:** GPL-2.0+

Chat flotante estilo WhatsApp para WordPress.  
Fuera de horario el bot responde automáticamente con palabras clave. En horario de oficina el agente atiende desde el panel (Bandeja).

---

## ✅ Características

- Burbuja flotante estilo WhatsApp (burbujas, ticks ✓✓, animación de escritura)
- **Bot por palabras clave** configurable desde el BO — sin API externa, sin costo
- **Flujo guiado de captura de datos**: nombre → email del visitante
- Horarios de oficina por día con zona horaria configurable
- Días festivos personalizables
- **Bandeja de conversaciones** para el agente con respuestas en tiempo real (SSE)
- **Contactos capturados**: tabla con todos los visitantes que dejaron datos, con búsqueda, filtros y descarga CSV
- Notificaciones por email al recibir el primer mensaje fuera de horario
- Una sola fila por conversación en la BD (mensajes en JSON — escala sin problema)
- Compatible con PHP 7.2+

---

## 🚀 Instalación

1. Descarga el ZIP del plugin
2. En WordPress ve a **Plugins → Añadir nuevo → Subir plugin**
3. Selecciona el ZIP y haz clic en **Instalar ahora**
4. Haz clic en **Activar**

El plugin crea automáticamente las tablas necesarias al activarse.

> **Actualización:** si ya tenías una versión anterior instalada, desactiva el plugin, sube el nuevo ZIP y vuelve a activar. La migración de datos es automática.

---

## ⚙️ Configuración inicial

### 1. Horarios → Chat Bot → Horarios

| Campo | Descripción |
|---|---|
| Zona horaria | Selecciona tu zona (ej. `America/La_Paz`) |
| Horario por día | Activa cada día y define apertura/cierre |
| Días festivos | Fechas en que la oficina permanece cerrada |
| Mensaje fuera de horario | Banner que verá el usuario cuando la oficina esté cerrada |
| Mensaje de bienvenida | Primer mensaje que muestra el chat al abrirse |
| Información de la empresa | Texto opcional sobre tu negocio |

### 2. Respuestas del Bot → Chat Bot → Respuestas del Bot

El bot funciona **solo fuera del horario de atención**.

Cada regla tiene:
- **Palabras clave** — separadas por coma (ej. `precio, costo, cuánto cuesta`)
- **Respuesta** — lo que el bot le dirá al usuario cuando detecte esas palabras

**Motor de coincidencia (scoring):**

| Tipo de coincidencia | Puntaje |
|---|---|
| Frase exacta encontrada | Alto |
| Todas las palabras presentes (cualquier orden) | Medio |
| Alguna palabra coincide | Bajo |
| Sin coincidencia | Respuesta genérica |

Tildes y mayúsculas se ignoran automáticamente.

**Flujo guiado de captura de datos:**

Antes de responder preguntas, el bot pide nombre y email al visitante:

```
Mensaje 1 (saludo)  → Bot pide nombre
Mensaje 2           → Bot guarda nombre, pide email
Mensaje 3           → Bot guarda email, confirma y responde consulta
Mensaje 4+          → Bot responde directamente con keywords
```

> Los datos capturados se guardan en la BD y aparecen en **Chat Bot → Contactos**.

**Respuesta genérica:** se muestra cuando ninguna keyword coincide.

Usa el botón **▶ Probar** para testear cualquier mensaje antes de publicar.

### 3. Notificaciones → Chat Bot → Notificaciones 📧

Envía un email cuando llega el **primer mensaje** de una conversación fuera de horario.

| Campo | Descripción |
|---|---|
| Activar | Habilita/deshabilita las notificaciones |
| Emails destinatarios | Uno por línea o separados por coma |
| Asunto | Usa `{site}` para incluir el nombre del sitio |

### 4. Apariencia → Chat Bot → Apariencia

| Campo | Descripción |
|---|---|
| Título | Nombre en la cabecera del chat |
| Nombre del bot | Cómo se identifica el bot |
| Ícono (emoji) | Avatar del bot |
| Placeholder | Texto del campo de mensaje |
| Color principal | Color de la burbuja y cabecera |
| Posición | Derecha o izquierda de la pantalla |

---

## 📬 Bandeja de conversaciones

**Chat Bot → Bandeja 📬**

- Lista de conversaciones con preview del último mensaje
- Badge en conversaciones con mensajes sin leer
- Filtro por estado: Abiertas / Pendientes / Resueltas
- Búsqueda por nombre o email
- Historial completo del chat con etiquetas Bot / Agente / Usuario
- El agente puede responder directamente desde el panel
- Cambio de estado (Abierta / Pendiente / Resuelta)
- Actualización en tiempo real via SSE — sin polling

---

## 👥 Contactos capturados

**Chat Bot → Contactos 👥**

Tabla de todos los visitantes que dejaron nombre y/o email.

**Columnas:** ID · Nombre · Email · Estado · Mensajes · Primer contacto · Última actividad · Ver chat

**Filtros:** Todos / Con email / Con nombre / Sin email

**Búsqueda** por nombre o email.

**⬇ Descargar CSV** — exporta los resultados con el filtro activo. Incluye BOM UTF-8 para que Excel lo abra correctamente con tildes y caracteres especiales.

**Estadísticas rápidas:**
- Total de conversaciones
- Conversaciones con email
- Conversaciones con nombre
- Conversaciones de hoy

---

## 🏗️ Estructura de archivos

```
wp-chat-bot/
├── wp-chat-bot.php               # Plugin principal, hooks, REST API, cron
├── README.md
├── includes/
│   ├── class-db.php              # Base de datos (JSON por conversación)
│   ├── class-schedule.php        # Lógica de horarios y zona horaria
│   ├── class-bot.php             # Motor de respuestas y flujo guiado
│   ├── class-chat-handler.php    # Endpoints REST del chat
│   ├── class-mailer.php          # Notificaciones por email
│   └── class-sse-server.php      # Push en tiempo real (Server-Sent Events)
├── admin/
│   ├── class-admin.php           # Panel BO: menús, horarios, apariencia, bot
│   ├── class-inbox.php           # Bandeja de conversaciones
│   └── class-contacts.php        # Tabla de contactos + descarga CSV
└── assets/
    ├── chat.js / chat.css        # Frontend del chat (burbuja flotante)
    ├── inbox.js / inbox.css      # Bandeja del agente
    └── admin.js / admin.css      # Panel de administración
```

---

## 🗄️ Base de datos

El plugin crea **3 tablas** al activarse:

| Tabla | Descripción |
|---|---|
| `wp_wpcb_conversations` | Una fila por sesión. Los mensajes se guardan como JSON en la columna `messages` |
| `wp_wpcb_pending_bot` | Cola de respuestas diferidas del bot |
| `wp_wpcb_sse_signals` | Señales de push para la Bandeja en tiempo real |

**¿Por qué JSON?**  
Una sola fila por conversación elimina el crecimiento exponencial. 10.000 conversaciones de 20 mensajes = 10.000 filas en lugar de 200.000.

**Migración automática desde versiones anteriores:**  
Si venías del esquema con tabla `wp_wpcb_messages` separada, al activar esta versión el plugin migra todos los mensajes al campo JSON y elimina la tabla vieja. No se pierde ningún dato.

---

## 🔧 Requisitos

| | Mínimo | Recomendado |
|---|---|---|
| WordPress | 5.9 | 6.4+ |
| PHP | 7.2 | 8.1+ |
| MySQL | 5.7 | 8.0+ |
| MariaDB | 10.2 | 10.6+ |
| HTTPS | Recomendado | Sí |

---

## 🔄 Flujo de funcionamiento

```
Usuario envía mensaje
        │
        ▼
  ¿Oficina abierta?
   ┌────┴────┐
  SÍ        NO
   │         │
   ▼         ▼
Agente   ¿Tiene nombre y email?
atiende   ┌──────┴──────┐
desde     NO            SÍ
Bandeja   │             │
          ▼             ▼
     Flujo guiado   Motor keywords
     nombre→email   (scoring)
          └──────┬──────┘
                 ▼
          Respuesta del bot
          guardada en JSON
                 │
                 ▼
          Email de notificación
          (solo primer mensaje)
```

---

## 📝 Notas técnicas

- **SSE vs WebSocket:** se usa SSE porque no requiere servidor adicional ni configuración especial. El cliente reconecta automáticamente cada ~50 segundos o ante desconexión.
- **El bot no responde en horario de oficina.** Si la oficina está abierta, el mensaje llega a la Bandeja y el agente atiende directamente.
- **Limpieza automática (cron diario):** elimina conversaciones con más de 30 días de inactividad y entradas de bot completadas con más de 2 días de antigüedad.
- **Compatibilidad:** el código no usa `match()`, arrow functions `fn()`, ni el operador `?->` para garantizar compatibilidad desde PHP 7.2.
