<?php

namespace classes\plugins;

/**
 * Класс взаимодействия с внешними сервисами по средством запросов
 * Реализован по правилам REST API
 */
// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep credentials at the configured destination
class HTTPRequester {

    /**
     * Выполняет HTTP-GET запрос
     * @param string $url URL для запроса
     * @param array $params Параметры запроса
     * @param array $header Заголовки запроса
     * @return string Ответ сервера или пустая строка, если запрос не удался или пуст
     * @throws Exception В случае ошибки выполнения запроса
     */
    public static function HTTPGet(string $url, array $params, array $header = [], bool $allowRedirects = false): string {
        $query = http_build_query($params);
        $urlWithParams = $query === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . $query;
        return self::HTTPRequest($urlWithParams, 'GET', null, $header, $allowRedirects);
    }

    /**
     * @description Make HTTP-POST call
     * @param string $url URL для запроса
     * @param array $params Параметры запроса
     * @param bool $json Отправлять параметры в формате JSON
     * @param array $header Заголовки запроса
     * @return string HTTP-Response body or an empty string if the request fails or is empty
     * @throws Exception В случае ошибки выполнения запроса
     */
    public static function HTTPPost(string $url, array $params = [], bool $json = false, array $header = [], bool $allowRedirects = false): string {
        $query = $json ? json_encode($params) : http_build_query($params);
        $header = $json ? array_merge(['Content-Type: application/json'], $header) : $header;
        return self::HTTPRequest($url, 'POST', $query, $header, $allowRedirects);
    }

    /**
     * Выполняет HTTP-PUT запрос
     * @param string $url URL для запроса
     * @param array $params Параметры запроса
     * @param bool $json Отправлять данные в формате JSON
     * @param array $header Заголовки запроса
     * @return string Ответ сервера или пустая строка, если запрос не удался или пуст
     * @throws Exception В случае ошибки выполнения запроса
     */
    public static function HTTPPut(string $url, array $params = [], bool $json = false, array $header = []): string {
        $query = $json ? json_encode($params) : http_build_query($params);
        return HTTPRequester::HTTPRequest($url, 'PUT', $query, $header);
    }

    /**
     * Выполняет HTTP-DELETE запрос
     * @param string $url URL для запроса
     * @param array $params Параметры запроса
     * @param bool $json Отправлять данные в формате JSON
     * @param array $header Заголовки запроса
     * @return string Ответ сервера или пустая строка, если запрос не удался или пуст
     * @throws Exception В случае ошибки выполнения запроса
     */
    public static function HTTPDelete(string $url, array $params = [], bool $json = false, array $header = []): string {
        $query = $json ? json_encode($params) : http_build_query($params);
        return HTTPRequester::HTTPRequest($url, 'DELETE', $query, $header);
    }

    /**
     * Отправляет сформированный запрос на удаленный сервер.
     * @param string $url Полный адрес запроса.
     * @param string $method Метод REST API.
     * @param string|array|null $params Строка или массив с параметрами.
     * @param array $header Заголовки запроса.
     * @param bool $allowRedirects Разрешение перехода по HTTP redirect для публичных запросов.
     * @return string Ответ сервера.
     * @throws Exception В случае ошибки выполнения запроса.
     */
    public static function HTTPRequest(string $url, string $method = 'POST', $params = [], array $header = [], bool $allowRedirects = false): string {
        $method = strtoupper($method);
        $body = $params === null || in_array($method, ['GET', 'HEAD'], true)
            ? null
            : (is_string($params) ? $params : http_build_query($params));
        if (function_exists('curl_init')) {
            return self::curlRequest($url, $method, $body, $header, $allowRedirects);
        }
        return self::streamContextRequest($url, $method, $body, $header, $allowRedirects);
    }

    /**
     * Выполняет запрос через cURL.
     */
    private static function curlRequest(string $url, string $method, ?string $body, array $header, bool $allowRedirects): string {
        if (!count($header)) {
            $header = ['Content-Type: application/json'];
        }
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $header);
        curl_setopt($curl, CURLOPT_HEADER, false);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true); // Включить проверку SSL
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, $allowRedirects);
        curl_setopt($curl, CURLOPT_MAXREDIRS, 5);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        if ($method === 'HEAD') {
            curl_setopt($curl, CURLOPT_NOBODY, true);
        }
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        if ($response === false) {
            throw new \RuntimeException('HTTP transport failed (' . curl_errno($curl) . ').');
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!$allowRedirects && $status >= 300 && $status < 400) {
            throw new \RuntimeException('HTTP redirect is disabled.');
        }
        return $response;
    }

    /**
     * Выполняет запрос через контекст потока PHP.
     */
    private static function streamContextRequest(string $url, string $method, ?string $body, array $header, bool $allowRedirects): string {
        $contextOptions = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $header),
                'ignore_errors' => true,
                'follow_location' => $allowRedirects ? 1 : 0,
                'max_redirects' => 5,
                'timeout' => 30,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true
            ]
        ];
        if ($body !== null) {
            $contextOptions['http']['content'] = $body;
        }
        $context = stream_context_create($contextOptions);
        http_clear_last_response_headers();
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            throw new \RuntimeException('HTTP stream transport failed.');
        }
        $headers = http_get_last_response_headers();
        if (!$allowRedirects && preg_match('~^HTTP/\S+ 3\d\d\b~', $headers[0] ?? '')) {
            throw new \RuntimeException('HTTP redirect is disabled.');
        }
        return $response;
    }

}
