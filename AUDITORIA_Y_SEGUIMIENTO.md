# Auditoría y seguimiento — Ruby Cristancho

Intervención del 2026-12-09. Este archivo registra el estado inicial, cada hallazgo, la corrección aplicada y cómo se verificó.

Estados posibles:
- **Pendiente**: no se ha trabajado.
- **Corregido**: el cambio está hecho y compila, pero no se probó de punta a punta.
- **Verificado**: hay una prueba automática o una comprobación real que lo confirma.
- **Bloqueado**: depende de una decisión, una credencial o el entorno.

## 1. Estado inicial

### Tecnologías

| Parte | Tecnología |
|---|---|
| Backend | PHP 8.4.21, Laravel 13.35, Sanctum 4 (SPA con cookies), API JSON en la raíz del repositorio |
| Base de datos | MariaDB 13.0.2 (`beautysalon`); pruebas en `beautysalon_testing` con `DatabaseTransactions` |
| Frontend | Angular 22 (componentes standalone y signals), TypeScript 6, Tailwind 3.4, Vitest; está en `frontend/`, que es otro repositorio git |
| Conexión | `ng serve` en :4200 con proxy de `/api` y `/sanctum` hacia :8000; cookie de sesión + XSRF |

### Módulos

| Grupo | Módulos |
|---|---|
| Día a día | Panel, Citas, Venta de servicios (consumos), Venta de productos, Detalle de venta (abonos y anulación) |
| Inventario | Productos, Inventario valorizado |
| Egresos | Gastos, Facturas de proveedor (compras), Adelantos a profesionales |
| Resultados | Cierre semanal (con liquidación por profesional), Ingresos y egresos (semanal y mensual) |
| Ajustes | Servicios, Clientes, Profesionales (con horario), Proveedores, Categorías |
| Administración | Usuarios, Permisos por rol, Configuración |

En el backend también se conservan el registro de auditoría y la documentación de la API.

### Línea base antes de los cambios

- `php artisan test`: 70/70 pruebas.
- `ng build`: sin errores ni advertencias.
- Pruebas del frontend: 1 archivo, el de ejemplo.
- No hay ESLint configurado.
- Playwright existe como plugin, pero no tiene navegador instalado.

## 2. Hallazgos

| ID | Prioridad | Módulo | Archivo(s) | Descripción | Riesgo | Solución | Estado |
|---|---|---|---|---|---|---|---|
| A-01 | ALTO | Profesionales / seguridad | `routes/api.php` | Crear, editar, borrar profesionales y cambiar su % solo exigía sesión iniciada. Un consultor podía cambiar lo que se le paga a cada profesional. | Pagos alterados sin autorización | Permiso nuevo `profesionales.operar` (migración `2026_12_10_000003`). Consultar sigue abierto a todos. | Verificado (`SeguridadTest`) |
| A-02 | ALTO | Servicios | `ServicioController`, `Servicio::tieneHistorial` | Eliminar un servicio solo revisaba las citas. Si estaba usado en ventas de servicio o en ventas, se borraba definitivamente y esas ventas quedaban sin servicio. | Pérdida de historial | Si tiene citas, ventas de servicio o ventas, se desactiva. | Verificado |
| A-03 | ALTO | Profesionales | `EstilistaController`, `Estilista::tieneHistorial` | Igual que A-02: se borraba (de forma lógica) un profesional con ventas o adelantos. Su nombre desaparecía de liquidaciones e historial. | Liquidaciones incompletas | Se desactiva si tiene citas, ventas, adelantos o productos usados. | Verificado |
| A-04 | ALTO | Usuarios | `UsuarioController::update` | Se le podía quitar el rol al único administrador. | Nadie podría entrar a Usuarios ni a Configuración | Se rechaza con 422. | Verificado |
| A-05 | ALTO | Fechas (7 pantallas) | `consumos-form`, `productos-vendidos`, `gastos-form`, `compras-form`, `citas-list`, `reportes-cierres` | La fecha "de hoy" se calculaba en UTC. En Colombia, desde las 7 p. m. salía el día siguiente: una venta del domingo en la noche caía en la semana siguiente. | Ventas y gastos en el día o la semana equivocados | Helper `core/fechas.ts::hoyLocal()`. | Verificado (prueba unitaria; a las 10 p. m. el navegador mostró 09/12, no 10/12) |
| A-06 | MEDIO | Base de datos | `2026_12_10_000004_claves_foraneas_integridad.php` | 31 columnas `*_id` de las tablas en uso tenían índice pero no clave foránea. | Referencias rotas posibles | Claves RESTRICT (CASCADE solo en franjas de agenda y líneas de factura). La migración omite la columna si encuentra datos rotos; no había ninguno. Se ejecutó en las dos bases. | Verificado (`test_la_base_impide_borrar_un_servicio_con_citas` y nueva auditoría de esquema) |
| A-07 | MEDIO | 9 listados | Citas, Gastos, Servicios, Clientes, Profesionales, Proveedores, Usuarios, Venta de productos; `shared/paginador` | El backend pagina (15–50 por página), pero esas pantallas no tenían controles. Lo que pasaba de la primera página no se podía ver. | Registros "invisibles" | Componente `Paginador` compartido; la página vuelve a 1 al filtrar. | Corregido (compila; no se vio con datos de más de una página porque la base está casi vacía) |
| A-08 | MEDIO | Sesión | `error.interceptor.ts`, `auth.service.ts` | Si la sesión vencía, cada pantalla mostraba "No se pudo cargar" sin llevar al login. | Usuario atascado | Un 401 fuera de `/login`, `/me` y `/logout` limpia la sesión y abre el login. | Corregido (compila; no se forzó un vencimiento real) |
| A-09 | MEDIO | Menú / rutas | `core/permisos.ts`, `auth.guard.ts`, `layout.ts`, `UserResource` | El menú mostraba todos los módulos a cualquier rol, y las pantallas respondían 403. | Confusión; formularios que no se pueden guardar | `/api/me` devuelve `permisos`; el menú y las rutas se filtran con la misma regla. | Verificado (pruebas unitarias de la regla y prueba de `/me`); el menú con un usuario no administrador no se vio en el navegador |
| A-10 | MEDIO | CORS | `config/cors.php` | Los orígenes de desarrollo (localhost, IP LAN, `.test`) también se aceptaban en producción. | Superficie innecesaria | Solo se aceptan fuera de `APP_ENV=production`; en producción, solo `FRONTEND_URL`. | Corregido |
| A-11 | MEDIO | Responsive | 9 barras de filtros, Productos | Entre 1024 y 1279 px se metían 4–6 filtros en una línea ("Toda", "Nom" cortados) y los (?) se montaban sobre los títulos de las tarjetas. | Pantallas ilegibles en portátil | Pasan a una línea desde 1280 px; antes, dos columnas. | Verificado (recorrido de 29 rutas a 375, 768, 1024 y 1280 px sin desbordes) |
| A-12 | MEDIO | Citas en celular | `citas-list` | Tabla de 8 columnas con desplazamiento lateral; estados como `en_progreso`; el botón "Nueva cita" aparecía sin permiso. | Uso difícil en el celular | Tarjetas en celular y tabla desde 768 px; etiquetas legibles; botón según permiso. | Corregido (vista vacía revisada; tarjetas con datos no vistas porque no hay citas) |
| A-13 | BAJO | Agenda de profesionales | `estilistas-detail` | Formulario apretado (día y horas cortados). | Visual | Horario de lunes a domingo, una fila por día, con validación de horas. | Verificado (navegador, celular y escritorio) |
| A-14 | BAJO | Compras / Gastos | `compras-*`, `gastos-form`, `configuracion` | Quedaban controles "Afectar caja" que ya no hacían nada. | Confusión | Eliminados. | Corregido |
| A-15 | BAJO | Categorías | `Categoria*Controller` | La pantalla mostraba solo 15 categorías por tipo y no tiene paginación. | Categorías ocultas | Límite de 100 por tipo. | Corregido |
| A-16 | BAJO | Rendimiento | `ReporteService::dashboard`, `BalanceService` | El panel hace 127 consultas y el balance mensual 76, porque suman día por día. Son sumas indexadas y acotadas por los días del período (123 ms con la base actual). | Lentitud si el volumen crece mucho | No se cambió: reescribir cálculos de dinero ya probados tiene más riesgo que beneficio hoy. | Pendiente (documentado) |
| A-17 | BAJO | UI de permisos | Pantallas de detalle | Los botones Editar o Eliminar siguen visibles para quien no tiene permiso de operar. El backend responde 403 y la pantalla muestra el mensaje. | Visual | Usar `auth.puede(...)` en cada plantilla. | Pendiente |
| A-18 | BAJO | Infraestructura | `.env` | `CACHE_STORE=database`: cada petición hace 4 lecturas de caché (limitador de peticiones). | Carga extra en la base | En producción, `file` o `redis`. | Pendiente (despliegue) |
| A-19 | MEDIO | Negocio | `CompraService` | Una factura de proveedor crea sola un gasto "Productos". Además, el costo de los productos se resta al usarlos o venderlos, así que la utilidad puede contarlos dos veces. | Utilidad subestimada | Decisión de la clienta: qué debe contar. | Bloqueado (decisión del propietario) |
| A-20 | BAJO | Base de datos | Tablas `caja*`, `atenciones*`, `pagos`, `mantenimientos` | Módulos retirados, sin claves foráneas. | Ninguno (no se escriben) | Se conservan, con sus datos, por regla de no borrar tablas. | Documentado |
| A-21 | ALTO | Autenticación | `routes/api.php` (login, me, logout) | Las tres rutas llevaban el grupo `web` encima de `statefulApi()`: cookies y sesión se procesaban dos veces y la sesión se perdía desde la segunda petición (y al recargar). Antes se atribuyó al entorno; era un error de la app. | Usuarios expulsados al login al recargar o tras la primera acción | Se quitó `web` de las tres rutas. | Corregido y verificado (curl por el proxy :4200: me/me/estilistas/dashboard 200, logout 200, me después de logout 401; Chrome con Playwright: recarga completa conserva la sesión) |
| A-22 | MEDIO | Fechas | `config/app.php` | Zona horaria UTC: desde las 7 p. m. "hoy" y la semana en curso apuntaban al día siguiente en el servidor. | Fechas por defecto y cierres corridos un día en la noche | `timezone` = `APP_TIMEZONE` (por defecto `America/Bogota`); añadido a `.env.example`. | Corregido y verificado (`now()` da la hora local; 77/77 pruebas) |
| A-23 | BAJO | Diseño | Tarjetas, campos y filas de formularios | Tarjetas de resumen de distinto alto (la que tenía la etiqueta en dos líneas quedaba más alta), filas de tarjetas desparejas (Venta de servicios, Cierre semanal), campos de fecha/lista/texto con alturas distintas, botones Filtrar desalineados, fila de productos con subtotal y botón "×" fuera de línea, textos de listas cortados. | Pantallas asimétricas | `InfoStatCard` ocupa todo el alto y alinea el valor abajo; `input.field`/`select.field` miden 44 px y los botones 44 px (32 px los pequeños); tarjetas laterales estiradas o pareadas por fila; filas de productos (venta y factura) con columnas de 12 y botón de quitar del mismo alto; etiquetas y opciones acortadas. | Corregido y verificado (Playwright en Chrome, 29 rutas a 1366, 1280, 1024, 768 y 375 px: sin cajas ni controles desiguales, sin listas cortadas ni desbordes) |

**Totales**:
- Hallazgos: 23.
- Corregidos: 18 (12 verificados con prueba o en el navegador y 6 solo compilados).
- Pendientes documentados: 3 (A-16, A-17, A-18).
- Bloqueados: 1 (A-19).
- Documentado sin cambio: 1 (A-20).

## 3. Cambios en la base de datos (incrementales, sin borrar datos)

| Migración | Qué hace | Ejecutada en |
|---|---|---|
| `2026_12_10_000003_permiso_profesionales` | Inserta el permiso `profesionales.operar`, apagado para empleado y consultor | `beautysalon`, `beautysalon_testing` |
| `2026_12_10_000004_claves_foraneas_integridad` | 31 claves foráneas (RESTRICT o CASCADE); omite y registra en el log cualquier columna con datos rotos | `beautysalon`, `beautysalon_testing` |

Las dos tienen `down()`. No se usó `migrate:fresh`, `reset` ni `db:wipe`, y no se borró ningún registro.

Auditoría de esquema después de los cambios:
- Claves foráneas: RESTRICT=31, CASCADE=11, SET NULL=11.
- Huérfanos: ninguno.
- Duplicados en catálogos: ninguno.
- Dinero guardado en float: ninguno.
- Migraciones pendientes: ninguna.

## 4. Verificaciones ejecutadas (resultado final)

| Verificación | Resultado |
|---|---|
| `php artisan test` | 77/77 pruebas, 393 aserciones; incluye el nuevo `SeguridadTest` (7 pruebas) |
| `./vendor/bin/pint --dirty` | Sin pendientes (corrigió el orden de imports en `User.php`) |
| Sondeo de los GET de la API como admin, contra la base real dentro de una transacción revertida | 36 respuestas 200 y ningún 500; el 422 de `/api/adelantos` es correcto (exige fechas). 10 rutas no se probaron porque no hay datos (no hay productos, ventas, etc.) |
| `ng build` (producción) | Sin errores ni advertencias |
| `tsc --noEmit -p tsconfig.app.json` | Sin errores |
| `ng test` (Vitest) | 8/8 pruebas (nuevo `core/permisos.spec.ts`) |
| Navegador, sesión real, 29 rutas | Sin desbordes horizontales ni errores de carga a 375, 768, 1024 y 1280 px |
| Playwright en Chrome, 29 rutas, medición de simetría | Sin tarjetas ni controles de distinto alto por fila, sin listas cortadas ni desbordes a 1366, 1280, 1024, 768 y 375 px |

No ejecutado:
- ESLint: no está configurado.
- Pruebas E2E automatizadas guardadas en el repositorio: no hay; la revisión con Playwright fue un recorrido guiado.

## 5. Comandos

Backend (raíz del repositorio):

```powershell
composer install
php artisan migrate --force
php artisan serve
```

```powershell
php artisan test
```

Frontend (`frontend/`):

```powershell
npm install
npm start
```

```powershell
npx ng build
```

```powershell
npx ng test --watch=false
```

## 6. Recomendaciones para el despliegue

- **`.env` de producción**:
  - `APP_ENV=production`, `APP_DEBUG=false` y `APP_URL` con el dominio real.
  - `FRONTEND_URL`, `SANCTUM_STATEFUL_DOMAINS` y `SESSION_DOMAIN` con el dominio del frontend.
  - `SESSION_SECURE_COOKIE=true` con HTTPS.
- **Caché**: `CACHE_STORE=file` o `redis` (A-18).
- **Optimización**: ejecutar `php artisan config:cache` y `php artisan route:cache` después de cada despliegue.
- **Migraciones**: `php artisan migrate --force`. Son incrementales y protegidas con `hasTable`/`hasColumn`.
- **Permisos**: revisar en Usuarios → Permisos por rol quién debe tener `profesionales.operar`. Por defecto solo el administrador.
- **Pendiente con la clienta**: A-19 (doble conteo de compras en la utilidad).
