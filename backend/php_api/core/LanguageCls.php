<?php

namespace Core;


class LanguageCls
{
	protected array $supported = ['ar', 'en'];
	protected string $defaultLang = "ar";
	protected string $lang = "en";

	protected array $str = [];

	public function __construct()
	{
		$this->lang = $_SESSION['lang'] ?? $this->defaultLang;
	}

	public function myLang(): string
	{
		return $this->lang;
	}
	public function langKey(?string $l = null): int
	{
		return (array_search($l ?? $this->lang, $this->supported) ?? 0) + 1;
	}

	public function getDefaultLang()
	{
		return $this->defaultLang;
	}

	public function start(string|null $lang, $prefix = '')
	{
		if ($lang != null) {
			if (in_array($lang, $this->supported)) {
				$this->lang = $lang;
			}
		}
		$this->str = $this->loadLangFile($this->lang, $prefix);
	}



	public function get(string ...$k): string
	{
		$str = "";
		foreach ($k as $v) {
			$str .= " " . ($this->str[$v] ?? $v);
		}
		if ($str == "" || $str == " ") {
			return $k[0];
		}
		return trim($str);
	}

	public function getOtherLang(string $lang, string ...$k): string
	{
		$fileStr = $this->loadLangFile($lang);
		$str = "";
		foreach ($k as $v) {
			$str .= " " . ($fileStr[$v] ?? $v);
		}

		if ($str == "" || $str == " ") {
			return $k[0];
		}
		return trim($str);
	}



	public function getSupported(): array
	{
		return $this->supported;
	}



	protected function loadLangFile(string $lang, $prefix = '')
	{
		if (!in_array($lang, $this->supported)) {
			$lang = $this->defaultLang;
		}
		$json = file_get_contents(__DIR__ . "/../resources/lang$prefix/$lang.json");
		if (!$json) {
			return;
		}
		return json_decode($json, true) ?? [];
	}

}
