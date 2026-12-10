# Propuesta de simplificación — Ruby Cristancho

Fecha: 2026-12-09. Fuente: fotos del cuaderno del salón (semana 30 nov – 5 dic, Ruby y Jhohana) y notas de requerimientos del cliente, cruzadas con el código actual (`routes/api.php`, `app/Models`, `app/Services`, `frontend/src/app`).

## 1. Qué hace hoy el salón en el cuaderno

**Hoja diaria por profesional (Ruby, Jhohana):** cada día anota el servicio y lo cobrado (`color = 950.000`, `prueba = 25.000`, `retoque`, `peinado`, `hidratación`, `corte`, `maquillaje`, `cepillado`) y saca el total del día.

**Hoja de cierre semanal:**

| Concepto | Valor anotado | Lectura |
|---|---|---|
| Ruby | 6.465.560 → % → 3.232.780 | Lo cobrado en la semana (7.439.000 según la hoja diaria) menos ~973.440, probablemente el costo de producto. Luego 50 %. |
| Jhona | 1.221.050 → % → 640.525 | Mismo cálculo. Las cuentas a mano no cuadran exactas (50 % de 1.221.050 es 610.525). |
| Salón total | 3.842.905 | = 3.232.780 + 610.125. Es la **mitad del salón**. |
| Diezmo | 324.000 | Parece ser ~10 % de los 3.232.780 de Ruby. **Hay que confirmarlo.** |
| Alter Ego | 1.620.000 | Pago al proveedor de producto. |
| Gastos | 4.450.400 | Total de egresos de la semana. |
| **Cierre semana** | 3.842.905 − 4.450.400 = **−607.500** | Utilidad del salón en la semana. |

O sea, la regla de negocio central es:

> Por cada servicio: **cobro − costo de producto usado = base**. La base se reparte **50 % profesional / 50 % salón**. El cierre semanal es **parte del salón − egresos**.

## 2. Lo que pide el cliente (notas)

1. **Agendar cita:** nombre, teléfono, fecha de nacimiento, fecha y hora, servicio, responsable, precio, estado (pendiente, confirmada, atendida, cancelada), anticipo, saldo pendiente.
2. **Venta de servicio:** tipo de servicio, responsable, cobro, consumo (gramos, costo, tipo), fecha, utilidad del salón, utilidad de la persona (50 %), "prestado" (?), medio de pago. Filtros por fechas y responsable, con utilidad por persona y del salón.
3. **Venta de producto:** producto, tipo, unidades, precio de venta, costo, utilidad, medio de pago (efectivo, transferencia, datáfono).
4. **Inventario**, separado en dos:
   - Productos de venta: unidades disponibles, entradas por compras, salidas por ventas, stock, agotados resaltados, costo unitario, $ disponible.
   - Productos de consumo: stock (tubos, bolsas), consumo por día, ingreso por compra, costo, alerta de stock, $ disponible.
5. **Egresos** con fecha:
   - Fijos: servicios, arriendo, nómina (pago Ruby y Johana semanal).
   - Variables: consumo de productos, facturas de proveedor (valor total − abono), publicidad, mantenimiento del aire, gastos del salón, pelo.
   - Totales semanal y mensual.
6. **Balance general:** ingresos (servicios + productos), egresos y utilidad.

## 3. Cruce: requerimiento → qué ya existe → qué hacer

| # | Requerimiento | Ya existe | Falta / cambio |
|---|---|---|---|
| 1 | Agendar cita | `Cita`: cliente, estilista, servicio, `fecha_hora`, `precio`, `anticipo`, `saldo_pendiente`, `estado`. `Cliente` tiene `fecha_nacimiento` y `celular`. **Se reutiliza casi 100 %.** | Crear el cliente desde el mismo formulario de la cita (nombre, teléfono, fecha de nacimiento). Ocultar `en_progreso` y `duracion_minutos`, y renombrar "completada" como "atendida". |
| 2 | Venta de servicio | **Tres módulos hacen lo mismo:** `Consumo` ("Registro de productos": cobro + costo + gramos por estilista), `Atencion` ("Registro de clientes") y `Venta` tipo servicio. El cierre semanal elige uno de los tres para no duplicar (`CierreSemanalService::resumen`). | **Dejar solo `Consumo`** y llamarlo "Venta de servicio": ya tiene cobro, costo de producto en gramos, servicio, estilista y fecha. Falta agregar el **medio de pago** y el **% del profesional** (50 % por defecto, en `Estilista`), y calcular las dos utilidades. Hay que confirmar qué significa "prestado". |
| 3 | Venta de producto | "Productos vendidos" + `VentaService` (costo unitario, costo total, pagos). **Se reutiliza.** | Dejar solo los medios Efectivo, Transferencia y Datáfono (el seeder trae además Tarjeta, Nequi y Daviplata). Mostrar la utilidad en la lista. |
| 4 | Inventario venta / consumo | `Producto` con stock, `stock_minimo`, `costo_unitario`, `unidad_control` (gramo, ml, unidad, bolsa), lotes, movimientos e inventario valorizado. | **El campo `tipo_uso` (venta/consumo/ambos) se eliminó** en la migración del 15 de noviembre de 2026; hay que **restaurarlo** para tener las dos vistas. Agregar una vista de consumo por día (`RegistroDiarioService` ya agrupa las líneas de consumo). Ocultar medir envases, lotes, revisión de precios y vencimientos. |
| 5 | Egresos | `Gasto` (categoría, ámbito salón/casa, proveedor) y `Compra` con `CompraPago` (abonos y saldo): **las facturas de proveedor ya funcionan así.** | Agregar el tipo **fijo / variable** a `CategoriaGasto` y sembrar las categorías del cliente: servicios, arriendo, nómina, publicidad, mantenimiento del aire, gastos del salón, pelo, diezmo. Unir Gastos y Compras en una sola pantalla de "Egresos" con totales semanal y mensual. |
| 6 | Balance / cierre semanal | `ReporteService::estadoResultados` y `CierreSemanalService` (ingresos, costos, gastos, diezmo, neto). | **Cambiar la fórmula del cierre** a la del cuaderno: base por profesional, luego 50/50, luego parte del salón menos egresos. Hoy el sistema calcula el diezmo como el 10 % de la utilidad total, que no es lo que hace el cliente. |

## 4. Lo que sobra (lo que el cliente siente como "demasiado")

Hoy el menú tiene **22 entradas**. Lo que no aparece en ninguna nota del cliente:

| Módulo | Recomendación |
|---|---|
| Caja diaria (apertura, arqueo, cierre) | Ocultar. ⚠️ Antes hay que revisar que `VentaService::registrarPagos` y `CompraService::registrarPago` no exijan caja abierta. |
| Cierre diario + histórico de cierres diarios | Ocultar. El cliente cierra por semana. |
| Registro de clientes (`Atencion`) | Ocultar. Lo cubre "Venta de servicio". |
| Ventas (historial general) | Fusionar en "Ingresos" (servicios + productos). |
| Reportes: cartera, consumo, inventario por separado | Reducir a **Balance** + **Utilidad por persona**. |
| Auditoría | Mantener en el backend y quitarla del menú. |
| Recetas de servicio (`ServicioProducto`), `costo_mano_obra` | Ocultar. |
| Campos de producto: tono, marca, IVA, precio sugerido, vencimiento, "pendiente de confirmación" | Ocultarlos del formulario. |
| Categorías, Servicios, Profesionales, Proveedores, Clientes, Usuarios, Configuración | Agruparlos en un solo "Ajustes". |

## 5. Menú propuesto (7 entradas)

1. **Citas**
2. **Venta de servicios**: cobro, consumo de producto y reparto 50/50.
3. **Venta de productos**
4. **Inventario**: pestañas Venta y Consumo.
5. **Egresos**: gastos fijos y variables, más facturas de proveedor con abonos.
6. **Cierre semanal / Balance**: utilidad por persona y del salón.
7. **Ajustes**: catálogos, profesionales con su %, usuarios.

## 6. Plan sugerido (sin borrar datos)

- **Fase 1 — Limpiar (solo frontend, reversible):** ocultar del menú y de las rutas lo marcado en la sección 4, renombrar los módulos y dejar el menú de 7 entradas. El backend y los datos quedan intactos.
- **Fase 2 — Cerrar los huecos (backend + frontend):**
  - `porcentaje` en `Estilista` (50 % por defecto).
  - Medio de pago en `Consumo`.
  - Restaurar `tipo_uso` en `Producto`.
  - Tipo fijo/variable en `CategoriaGasto`.
  - Nueva fórmula del cierre semanal y el reporte de utilidad por persona.
- **Fase 3 — Retirar código muerto:** después de que el cliente use la versión simple unas semanas, quitar las rutas y pantallas que nadie usa (Caja, Cierre diario, Atenciones).

## 7. Respuestas del cliente (2026-12-09)

| # | Pregunta | Respuesta | Impacto en la fase 2 |
|---|---|---|---|
| 1 | ¿Qué es "Prestado"? | Un **adelanto** al profesional. | Registrar adelantos por profesional y descontarlos de su liquidación semanal. |
| 2 | ¿Sobre qué se calcula el diezmo? | El **10 % del sueldo de Ruby** (la dueña). | Diezmo = 10 % de la liquidación semanal de Ruby. Cuadra con el cuaderno: 10 % de 3.232.780 ≈ 324.000. Reemplaza el cálculo actual (10 % de la utilidad total). |
| 3 | ¿Ruby también se reparte 50/50? | Sí. Aunque sea la dueña, **cuenta como una empleada más**. | Ruby se registra como profesional con 50 %, igual que Johana. |
| 4 | "Pago Ruby / Johana semanal" | Son **dos pagos aparte**, uno por persona. | Liquidación semanal individual por profesional: su 50 % menos sus adelantos. ⚠️ Falta confirmar si ese pago también entra en "Gastos" del cierre, porque en el cuaderno los 4.450.400 de gastos no parecen incluirlo. |
| 5 | ¿Se separan los gastos de casa y de salón? | **Sí.** | Se mantiene `Gasto.ambito` (salón/casa). Solo los de salón entran al cierre. |
| 6 | ¿Qué costo de producto se resta antes del 50 %? | Aún no se sabe; **por ahora se digita manual**. | En la venta de servicio el costo de producto será un valor que se digita a mano. El cálculo por gramos queda opcional para más adelante. |

## 8. Fase 2 hecha (2026-12-09)

**Regla del cierre semanal** (`CierreSemanalService::resumen`):

- Por cada venta de servicio: base = cobrado − costo de producto (el costo digitado a mano; si no hay, la suma de los productos por gramos).
- El profesional recibe su `porcentaje` de la base (50 % por defecto) y el salón el resto. Una venta sin profesional queda toda para el salón.
- Neto del salón = parte del salón + (ventas de productos − su costo) − gastos pagados del salón. Los gastos de la casa no entran.
- Liquidación por profesional: su parte − sus adelantos de la semana = a pagar.
- Diezmo = `porcentaje_diezmo` (10 %) de la parte de quien tenga marcado "aplica diezmo" (Ruby). Es **informativo**: no se resta del salón ni del pago.

**Cambios:**

- Migraciones `2026_12_09_000001` y `2026_12_09_000002`:
  - `estilistas.porcentaje` y `estilistas.aplica_diezmo`.
  - `consumos.metodo_pago_id` y `consumos.costo_manual`.
  - Tabla `adelantos`.
  - `productos.tipo_uso`.
  - `categoria_gastos.tipo` (fijo/variable).
  - `cierres_semanales.liquidaciones` y `cierres_semanales.totales_salon`.
  - Categorías nuevas y el medio de pago "Datáfono".
- API:
  - `POST /consumos/guardar-venta` guarda una venta de servicio sin productos por gramos.
  - `GET|POST|DELETE /adelantos`.
  - `GET /productos?uso=venta|consumo`.
  - `GET /gastos` devuelve `total_periodo`, `total_fijos` y `total_variables`, y acepta el filtro `tipo_gasto`.
- Frontend:
  - Venta de servicio con medio de pago, costo manual y vista del reparto.
  - Profesionales con % y diezmo.
  - Pestañas de uso en Productos.
  - Totales fijos/variables en Gastos.
  - Cierre semanal con liquidación por profesional y registro de adelantos.

**Confirmado (2026-12-09):** el diezmo solo se muestra; no se descuenta del salón ni del pago de Ruby.

**Confirmado (2026-12-09):** el pago semanal de Ruby y Johana **es gasto fijo del salón**. No se registra a mano: es su parte de cada servicio (incluye los adelantos) y lo calcula el sistema. Así la utilidad de "Ingresos y egresos" es igual al neto del cierre semanal, sin contar el pago dos veces.

**Pendiente técnico:** el Balance general (`ReporteService`) sigue usando el costo por gramos, no el costo digitado a mano.

## 9. Gastos de la clienta e Ingresos / Egresos / Utilidad (2026-12-09)

Categorías del salón (migración `2026_12_10_000001_categorias_gasto_clienta`, constante `CategoriaGasto::CATEGORIAS_SALON`):

| Fijos | Variables |
|---|---|
| Servicios (luz, agua) | Publicidad |
| Arriendo (vivienda) | Gastos del salón |
| Nómina (Dayana u otras empleadas) | Pelo (extensiones) |
| Pago profesionales (automático, semanal) | Mantenimiento del aire |
| | Otros (la descripción del gasto es la observación) |

- Se desactivaron, sin borrarlas, las categorías que sobraban: Comisiones, Productos, Mantenimiento, Transporte, Alimentación y Diezmo.
- Confirmado (2026-12-09): **todas** las categorías de la lista, incluidos Arriendo (vivienda) y Servicios (luz, agua), son del salón.
- Las categorías de la casa siguen igual.
- Cada gasto sigue teniendo su ámbito (salón/casa); solo los del salón entran a los reportes.

Reporte **Ingresos y egresos** (`GET /reportes/balance?periodo=semana|mes&fecha=`, `BalanceService`; pantalla `/reportes/resultados`):

- **Ingresos** = servicios cobrados + venta de productos.
- **Egresos** = costo de productos + gastos fijos (incluye el pago a profesionales) + gastos variables.
- **Utilidad** = ingresos − egresos.
- El desglose es por día cuando se ve la semana y por semana cuando se ve el mes.

## 10. Fase 3 hecha: limpieza (2026-12-09)

**Se borró** (código; las tablas y sus datos siguen en la base):

- Caja diaria:
  - Pantalla, `CajaController` y `CajaService`.
  - Modelos `Caja`, `CajaMovimiento` y `CajaCierreDetalle`.
  - Permisos `caja.*` (migración `2026_12_10_000002`).
  - Las ventas, gastos y compras ya no generan movimientos de caja.
- Cierre diario: pantallas (cierre e histórico), `CierreDiarioController`, `CierreDiarioService` y el modelo.
- Registro de clientes (`Atencion`): pantallas, controlador y modelos.
- Ventas:
  - Se quitaron el historial y el formulario viejo de venta mixta (`GET/POST /ventas`).
  - Se conserva el detalle de venta (`/ventas/:id`) con abonos y anulación, porque lo usan Venta de productos y Citas.
- Reportes: inicio de reportes, consumo, cartera, estado de resultados viejo (`/reportes/resultados` de la API) y sus métodos de servicio.
- Auditoría: solo la pantalla. El registro de auditoría sigue en el backend.
- Modelo huérfano `Mantenimiento` y tipos/íconos del frontend que ya no se usaban.

**Cambio de comportamiento:** el bloqueo por "día cerrado" ahora es por **semana cerrada** (`CierreSemanalService::assertSemanaAbierta`).

- Si la semana está cerrada, no se pueden crear, editar ni borrar ventas de servicio, ventas de productos, gastos ni adelantos de esa semana.
- Para hacerlo hay que reabrirla primero en Cierre semanal.

Las pruebas útiles de `CierreDiarioTest` (costo por gramo, venta de productos, validaciones y gastos por ámbito) se pasaron a `RegistroProductosTest`.
