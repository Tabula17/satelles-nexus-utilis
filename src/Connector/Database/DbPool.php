<?php

namespace Tabula17\Satelles\Utilis\Connector\Database;

use PDO;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * Pool de conexiones de base de datos basado en Swoole Channel.
 *
 * Almacena conexiones reales creadas a partir de un DbConfig (PDO o nativas,
 * según la configuración). Diseñado para usarse dentro de corrutinas.
 */
class DbPool
{
    private Channel $pool;
    private(set) int $available = 0;
    private(set) int $used = 0;
    private(set) PoolStatusEnum $status = PoolStatusEnum::EMPTY;
    public ?string $lastError = null;

    /**
     * @param DbConfig $dbConfig Configuración base de la conexión.
     * @param int $size Tamaño del pool.
     */
    public function __construct(private readonly DbConfig $dbConfig, private(set) readonly int $size = 10)
    {
        $this->pool = new Channel($this->size);
    }

    /**
     * Inicializa el pool creando conexiones nuevas.
     */
    public function fill(): void
    {
        $this->close();
        $this->pool = new Channel($this->size);
        $this->available = 0;
        $this->used = 0;
        $this->lastError = null;

        if (!$this->dbConfig->canConnect()) {
            $this->status = PoolStatusEnum::UNREACHABLE;
            $this->lastError = $this->dbConfig->lastConnectionError ?? 'No se pudo conectar';
            return;
        }

        $err = 0;
        for ($i = 0; $i < $this->size; $i++) {
            try {
                $connection = $this->createConnection();
                $this->pool->push($connection);
                $this->available++;
            } catch (Throwable $exception) {
                $err++;
                $this->lastError = $exception->getMessage();
                $this->dbConfig->setLastConnectionError($exception->getMessage());
            }
        }

        if ($this->available === 0) {
            $this->status = $err > 0 ? PoolStatusEnum::ERROR : PoolStatusEnum::EMPTY;
            return;
        }

        $this->status = PoolStatusEnum::OK;
    }

    /**
     * Obtiene una conexión del pool.
     *
     * @param float $timeout Segundos a esperar. <= 0 usa el comportamiento por defecto del Channel.
     */
    public function pop(float $timeout = 0): mixed
    {
        $conn = $timeout > 0 ? $this->pool->pop($timeout) : $this->pool->pop();
        if ($conn !== false && $conn !== null && $this->available > 0) {
            $this->available--;
            $this->used++;
        }
        $this->refreshStatus();
        return $conn === false ? null : $conn;
    }

    /**
     * Devuelve una conexión al pool.
     */
    public function push(mixed $connection): bool
    {
        if ($connection === null) {
            return false;
        }

        $this->resetConnection($connection);

        $success = $this->pool->push($connection);
        if ($success) {
            $this->available++;
            if ($this->used > 0) {
                $this->used--;
            }
        }
        $this->refreshStatus();
        return $success;
    }

    /**
     * Cierra conexiones y vacía el pool.
     */
    public function clear(): void
    {
        $this->close();
    }

    /**
     * Cierra las conexiones disponibles y reinicia el estado.
     */
    public function close(): void
    {
        if (isset($this->pool)) {
            while (!$this->pool->isEmpty()) {
                $connection = $this->pool->pop(0.001);
                if ($connection === false || $connection === null) {
                    break;
                }
                $this->closeConnection($connection);
            }
            $this->pool->close();
        }

        $this->pool = new Channel($this->size);
        $this->available = 0;
        $this->used = 0;
        $this->status = PoolStatusEnum::EMPTY;
    }

    /**
     * Crea una nueva instancia con otro tamaño.
     */
    public function withSize(int $size): self
    {
        return new self($this->dbConfig, $size);
    }

    public function isFull(): bool
    {
        return $this->available === $this->size;
    }

    public function isEmpty(): bool
    {
        return $this->available === 0 && $this->used === 0;
    }

    public function available(): int
    {
        return $this->available;
    }

    /**
     * Nombre lógico de la conexión.
     */
    public function name(): string
    {
        return $this->dbConfig->name ?? basename($this->dbConfig::class) . spl_object_id($this);
    }

    public function config(): DbConfig
    {
        return $this->dbConfig;
    }

    private function createConnection(): mixed
    {
        // Usar una copia como plantilla para no compartir estado de conector cacheado.
        $config = $this->dbConfig->copy();
        $connection = $config->getConnector(true);
        if ($connection === null || $connection === false) {
            throw new \RuntimeException('El conector devolvió una conexión vacía');
        }

        // IMPORTANTE: DbConfig cierra el conector en __destruct(). Como esta copia
        // es solo una fábrica temporal, hay que desacoplar la conexión antes de que
        // salga de scope; de lo contrario se invalida el recurso (ej. sqlsrv).
        $this->detachConnection($config);
        return $connection;
    }

    private function detachConnection(DbConfig $config): void
    {
        if (method_exists($config, 'detachConnector')) {
            $config->detachConnector();
            return;
        }

        try {
            $ro = new \ReflectionObject($config);
            foreach (['pdoConnection', 'nativeConnection'] as $prop) {
                if ($ro->hasProperty($prop)) {
                    $p = $ro->getProperty($prop);
                    $p->setValue($config, null);
                }
            }
        } catch (\Throwable) {
            // Si no se puede desacoplar, dejamos el comportamiento anterior.
        }
    }

    private function resetConnection(mixed $connection): void
    {
        if ($connection instanceof PDO) {
            try {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
            } catch (Throwable) {
                // Si no se puede limpiar, igual se devuelve; el consumidor podrá descartarla.
            }
        }
    }

    private function closeConnection(mixed $connection): void
    {
        if ($connection instanceof PDO) {
            // PDO se libera al dejar de referenciarse; no hay close() explícito.
            return;
        }

        if (is_object($connection) && method_exists($connection, 'close')) {
            try {
                $connection->close();
            } catch (Throwable) {
            }
            return;
        }

        // Recursos nativos conocidos
        if (is_resource($connection)) {
            $type = get_resource_type($connection);
            try {
                match ($type) {
                    'pgsql link', 'pgsql link persistent' => pg_close($connection),
                    'oci8 connection', 'oci8 persistent connection' => oci_close($connection),
                    default => null,
                };
            } catch (Throwable) {
            }
        }

        // sqlsrv devuelve objetos tipo resource-object en versiones modernas
        if (is_object($connection) && function_exists('sqlsrv_close')) {
            try {
                @sqlsrv_close($connection);
            } catch (Throwable) {
            }
        }
    }

    private function refreshStatus(): void
    {
        if ($this->status === PoolStatusEnum::UNREACHABLE || $this->status === PoolStatusEnum::ERROR) {
            if ($this->available === 0 && $this->used === 0) {
                return;
            }
        }

        if ($this->available === 0 && $this->used === 0) {
            $this->status = PoolStatusEnum::EMPTY;
            return;
        }

        $this->status = $this->used >= $this->size ? PoolStatusEnum::BUSY : PoolStatusEnum::OK;
    }
}
