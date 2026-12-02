<?php
namespace Core;

use Core\LanguageCls;
use Core\ApiSecurity;

class Router
{
    protected array $config;
    protected string $namespace;
    protected array $urlParts = [];
    public function __construct()
    {
        define("MY_TIMEZONE", 'UTC'); // Global timezone
        define("COOKIE_EXPIRE", 2592000);//60*60*24*30

        $this->config = include __DIR__ . '/Config.php';
        if ($_SERVER["REQUEST_METHOD"] == "POST") {
            if (empty($_POST))
                $_POST = json_decode(file_get_contents('php://input'), TRUE);
        }
        $this->namespace = "App";

        $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $configuredBasePath = rtrim((string) ($this->config['base_path'] ?? ''), '/');
        $basePath = $configuredBasePath !== '' ? $configuredBasePath : ($scriptDir === '/' ? '' : $scriptDir);
        $requestUri = $basePath !== '' && str_starts_with($requestPath, $basePath)
            ? substr($requestPath, strlen($basePath))
            : $requestPath; 
        $this->urlParts = [];
        foreach (explode('/', trim(explode("?", $requestUri)[0], '/')) as $v) {
            $one = trim((string) \Core\InputsFilter(strtolower($v), "str"), "` \t\n\r\0\x0B");
            if ($one != "") {
                $this->urlParts[] = $one;
            }
        }

        $apiSecurity = new ApiSecurity($this->config);
        $isApi = strtolower($this->urlParts[0] ?? "") === "api";
        $this->urlParts = $apiSecurity->normalizeApiUrlParts($this->urlParts);

    }

    public function start()
    {
        $rs = ["code" => 404, "err" => null, "data" => []];
        $isPost = $_SERVER["REQUEST_METHOD"] == "POST";
        $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

        $isApi = strtolower($this->urlParts[0] ?? "") === "api";
        $apiSecurity = new ApiSecurity($this->config);

        if ($isApi && !$apiSecurity->validateApiKey()) {
            $this->jsonResponse([
                "code" => 401,
                "err" => ["invalid_api_key"],
                "msg" => ["invalid_api_key"],
                "data" => null,
            ]);
            return;
        }

        $clsName = $this->urlParts[0] ?? $this->config['default_controller'];
        $methodName = $this->urlParts[1] ?? $this->config['default_method'];

        $controllerName = ucfirst($clsName) . ucfirst($this->namespace) . "Controller";
        $controllerClass = "\\{$this->namespace}\\Controllers\\$controllerName";

        $appLanguageCls = new LanguageCls();
        $lang = null;
        if (isset($_POST["lang"]) || isset($_GET["lang"])) {
            $lang = \Core\InputsFilter($_POST["lang"] ?? $_GET["lang"]);
        } else if (isset($_COOKIE["lang"]) && !isset($_SESSION["lang"])) {
            $lang = \Core\InputsFilter($_COOKIE["lang"]);
        } else if (!isset($_SESSION["lang"])) {
            $lang = \Core\InputsFilter(explode("-", explode(",", $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? "")[0] ?? "")[0] ?? "ar");
        }

        if ($lang != null) {
            if (in_array($lang, $appLanguageCls->getSupported())) {
                $_SESSION["lang"] = $lang;
            }
        }
        $appLanguageCls->start($lang ?? $_SESSION["lang"] ?? null, '');
        define("APP_LANG", $appLanguageCls->langKey());
        if (class_exists($controllerClass)) {
            if (method_exists($controllerClass, $methodName)) {
                $rs["code"] = 200;
                
                $user = $apiSecurity->authenticatedUser();
                if ($isApi && empty($user) && strtolower($clsName) !== 'admin' && !$this->isPublicApiMethod($clsName, $methodName)) {
                    $this->jsonResponse([
                        "code" => 401,
                        "err" => ["invalid_token"],
                        "msg" => ["invalid_token"],
                        "data" => null,
                    ]);
                    return;
                }

                try {
                    $controllerInstance = new $controllerClass($appLanguageCls);
                    $rs = $this->callControllerMethod($controllerInstance, $methodName, $isPost, $rs, $user);
                } catch (\Exception $e) {
                    $exceptionCode = (int) $e->getCode();
                    $rs['code'] = $exceptionCode >= 400 && $exceptionCode < 600 ? $exceptionCode : 500;
                    $rs['err'] = [$e->getMessage()];
                    if (!empty($this->config['APP_DEBUG'])) {
                        $rs['notifications'] = [[
                            'type' => 'danger',
                            'content' => [
                                'title' => 'Error',
                                'message' => $e->getMessage() . ' (File: ' . $e->getFile() . ':' . $e->getLine() . ')'
                            ]
                        ]];
                    }
                } catch (\Error $e) {
                    $rs['code'] = 500;
                    $rs['err'] = [$e->getMessage()];
                    if (!empty($this->config['APP_DEBUG'])) {
                        $rs['notifications'] = [[
                            'type' => 'danger',
                            'content' => [
                                'title' => 'Fatal Error',
                                'message' => $e->getMessage() . ' (File: ' . $e->getFile() . ':' . $e->getLine() . ')'
                            ]
                        ]];
                    }
                }
            } else {
                $rs['code'] = 300;
                $rs['err'] = ["Method $methodName not found in $controllerName.".$this->urlParts[0]];
            }
        } else {
            $rs['code'] = 404;
            $rs['err'] = ["Controller $controllerClass not found."];
        }

        // Return JSON for POST requests or AJAX GET requests
        if ($isPost || $isAjax || $isApi) {
            if (isset($rs["data"]['css'])) {
                unset($rs["data"]['css']);
            }
            if (isset($rs["data"]['js'])) {
                unset($rs["data"]['js']);
            }
            if (empty($rs["data"])) {
                $rs["data"] = null;
            }
            
            // Translate error messages for mobile app API responses
            if (isset($rs["err"]) && is_array($rs["err"])) {
                $rs["err"] = array_map(function($errorKey) use ($appLanguageCls) {
                    // If it's a translation key, translate it; otherwise return as-is
                    return $appLanguageCls->get($errorKey);
                }, $rs["err"]);
                $rs["msg"] = $rs["err"];
            }
            
            $this->jsonResponse($rs);
        }
    }

    private function callControllerMethod(object $controllerInstance, string $methodName, bool $isPost, array $rs, array $user): array
    {
        $method = new \ReflectionMethod($controllerInstance, $methodName);
        $params = $method->getParameters();
        $count = count($params);

        if ($count >= 3) {
            return $controllerInstance->$methodName($isPost, $rs, $user);
        }

        if ($count === 2) {
            $firstType = $params[0]->getType();
            if ($firstType instanceof \ReflectionNamedType && $firstType->getName() === 'bool') {
                return $controllerInstance->$methodName($isPost, $rs);
            }

            return $controllerInstance->$methodName($rs, $user);
        }

        if ($count === 1) {
            return $controllerInstance->$methodName($rs);
        }

        return $controllerInstance->$methodName();
    }

    private function isPublicApiMethod(string $clsName, string $methodName): bool
    {
        $route = strtolower($clsName . '/' . $methodName);
        $publicRoutes = [
            'auth/index',
            'auth/loginbyid',
            'entry/initial',
            'entry/cities',
            'entry/login',
            'entry/googlelogin',
            'entry/register',
            'entry/checkidentity',
            'entry/nextusernumber',
            'entry/userbyemail',
            'services/banners',
            'services/details',
            'services/byid',
            'services/list',
            'services/groups',
            'generaldata/columns',
            'generaldata/userworkhours',
            'generaldata/usersworkhours',
            'helper/config',
            'helper/index',
            'admin/login',
        ];

        return in_array($route, $publicRoutes, true);
    }

    private function jsonResponse(array $rs): void
    {
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode($rs);
    }
}
