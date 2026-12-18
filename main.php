<?php
/**
 * Java on Windows (Eclipse Temurin builds from adoptium.net, per user, no admin needed) and Linux: OpenJDK from apt (Ubuntu/Debian),
 * or on Fedora (dnf) its own OpenJDK packages where it has the version (only the newest LTS) and Eclipse Temurin packages from
 * Adoptium's repository for the others (Fedora's adoptium-temurin-java-repository, which is off until a Temurin is installed).
 * Several major versions can be installed side by side, e.g. 8 for old Minecraft versions and 21+ for new ones.
 */
class e_java{
    // The newest long term support release, installed when no version is given.
    public const LATEST_LTS = 25;

    private static $installedCache = null;

    public static function init():void{
        // Questions need someone at a terminal, unattended runs skip them.
        if(!sysenv::terminalInfo()['tty']){
            return;
        }

        if(!self::installed()){
            echo "A package requires Java, would you like to install Java " . self::LATEST_LTS . " (the latest LTS)?\n";
            if(user_input::yesNo()){
                self::install();
            }
            return;
        }

        if(!self::isRegistered()){
            echo "A package requires Java, it is installed but not on " . (PHP_OS_FAMILY === 'Windows' ? "user " : "") . "PATH, would you like to add it?\n";
            if(user_input::yesNo()){
                self::register();
            }
        }
    }

    /**
     * Gets the major version of a Java executable, by default the java command on PATH.
     *
     * @param string|null $exe A java executable, or null for the one on PATH.
     * @return integer The major version (8, 17, 21, 25...), or 0 if there is no Java.
     */
    public static function version(?string $exe=null):int{
        $exe ??= cmd::which('java');
        if(!$exe || !is_file($exe)){
            return 0;
        }

        // The release file next to bin is instant, running java takes a moment.
        $real = realpath($exe) ?: $exe;
        $home = dirname(dirname($real));
        foreach([$home, dirname($home)] as $dir){ // dirname($home) for Java 8's jre/bin/java layout
            $release = @file_get_contents($dir . '/release');
            if(is_string($release) && preg_match('/^JAVA_VERSION="(\d+)(?:\.(\d+))?/m', $release, $m)){
                return self::major($m);
            }
        }

        // -version, not --version: Java 8 only has -version. It prints to stderr,
        // e.g. 'openjdk version "21.0.5" 2024-10-15' or 'java version "1.8.0_431"'.
        exec(cmd::arg($exe) . ' -version 2>&1', $out, $code);
        if($code === 0 && preg_match('/version "(\d+)(?:\.(\d+))?/', implode("\n", $out), $m)){
            return self::major($m);
        }
        return 0;
    }

    /**
     * Finds every installed Java, one per major version.
     *
     * @return array Major version => java executable, newest first. Empty if Java is not installed.
     */
    public static function installed():array{
        if(is_array(self::$installedCache)){
            return self::$installedCache;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            $patterns = [
                self::baseDir() . '/*/bin/java.exe',                        // this package's installs
                getenv('ProgramFiles') . '/*/*/bin/java.exe',               // e.g. Java\jdk-25, Eclipse Adoptium\jdk-21.0.5.11-hotspot
                getenv('ProgramFiles(x86)') . '/*/*/bin/java.exe',          // 32 bit Java 8 from java.com
            ];
        }
        else{
            $patterns = [
                '/usr/lib/jvm/*/bin/java',      // apt's and Fedora's OpenJDK, Temurin's packages (e.g. /usr/lib/jvm/temurin-17-jre)
                '/usr/lib/jvm/*/jre/bin/java',  // Java 8 JRE layout
            ];
        }

        $exes = [];
        foreach($patterns as $pattern){
            $exes = array_merge($exes, glob(str_replace('\\', '/', $pattern)) ?: []);
        }
        if($onPath = cmd::which('java')){
            $exes[] = $onPath; // anything else, e.g. Oracle's javapath or a manual install
        }

        $found = [];
        $seen = [];
        foreach($exes as $exe){
            $real = realpath($exe) ?: $exe;
            if(isset($seen[$real])){
                continue;
            }
            $seen[$real] = true;

            $major = self::version($exe);
            if($major > 0 && !isset($found[$major])){
                $found[$major] = PHP_OS_FAMILY === 'Windows' ? str_replace('/', '\\', $exe) : $exe;
            }
        }

        krsort($found);
        return self::$installedCache = $found;
    }

    /**
     * Finds a java executable.
     *
     * @param integer|null $major The major version wanted, or null for the java on PATH (or the newest installed if none is on PATH).
     * @param boolean $orNewer Accept the oldest installed version newer than $major if $major itself is not installed.
     *                         For Minecraft: 1.20.5+ needs 21 or newer, but 1.16.5 and older need exactly 8.
     * @return string|null The full path, or null if no matching Java is installed.
     */
    public static function path(?int $major=null, bool $orNewer=false):?string{
        $installed = self::installed();

        if($major === null){
            return cmd::which('java') ?? (reset($installed) ?: null);
        }
        if(isset($installed[$major])){
            return $installed[$major];
        }
        if($orNewer){
            foreach(array_reverse($installed, true) as $version => $exe){
                if($version > $major){
                    return $exe;
                }
            }
        }
        return null;
    }

    /**
     * Checks whether a bare java command works.
     *
     * @return boolean Whether java is on PATH.
     */
    public static function isRegistered():bool{
        return cmd::which('java') !== null;
    }

    /**
     * Installs a Java major version, does nothing if it is already installed.
     * It only becomes the java on PATH when there wasn't one already (on Linux apt picks the newest installed version instead),
     * use path() to run a specific version.
     *
     * @param integer $major The major version, e.g. 8, 17, 21 or 25.
     * @param boolean $jdk Install the full JDK (compiler included) instead of just the runtime, servers only need the runtime.
     * @return boolean Whether that version is installed now.
     */
    public static function install(int $major=self::LATEST_LTS, bool $jdk=false):bool{
        $existing = self::installed()[$major] ?? null;
        if($existing && (!$jdk || is_file(dirname($existing) . (PHP_OS_FAMILY === 'Windows' ? '\\javac.exe' : '/javac')))){
            mklog(1, "Java $major already installed");
            return self::register();
        }

        if(!(PHP_OS_FAMILY === 'Windows' ? self::installWindows($major, $jdk) : self::installLinux($major, $jdk))){
            return false;
        }

        self::$installedCache = null;
        if(!isset(self::installed()[$major])){
            mklog(3, "Java $major not found after installing");
            return false;
        }

        mklog(1, "Installed Java $major");
        return self::register();
    }

    /**
     * Makes the java command work using the newest installed version, does nothing if it already works.
     *
     * @return boolean Whether java is on PATH now.
     */
    public static function register():bool{
        if(self::isRegistered()){
            return true;
        }

        $installed = self::installed();
        if(!$installed){
            mklog(3, "Cannot register java on PATH: Java is not installed");
            return false;
        }

        $major = array_key_first($installed);
        if(!cmd::addToPath($installed[$major], 'java')){
            return false;
        }

        mklog(1, "Registered Java $major on PATH");
        return true;
    }

    //Windows
    private static function installWindows(int $major, bool $jdk):bool{
        $type = $jdk ? 'jdk' : 'jre';

        $tmp = 'temp\\e_java';
        if(!files::ensureFolder($tmp)){
            mklog(3, "Failed to ensure temporary download directory");
            return false;
        }
        $zip = $tmp . "\\temurin-$major-$type.zip";
        @unlink($zip); // left over from an earlier failed run, downloadFile won't overwrite it

        // Redirects to the newest Eclipse Temurin build of that version on GitHub.
        $url = "https://api.adoptium.net/v3/binary/latest/$major/ga/windows/x64/$type/hotspot/normal/eclipse?project=jdk";
        mklog(1, "Downloading Java $major ($type, Eclipse Temurin)");
        if(!downloader::downloadFile($url, $zip)){
            @unlink($zip);
            return false;
        }

        // Versions Temurin doesn't build get a JSON error instead of a zip, zips start with "PK\x03\x04".
        if(file_get_contents($zip, false, null, 0, 4) !== "PK\x03\x04"){
            mklog(3, "Eclipse Temurin has no Java $major $type for Windows x64");
            @unlink($zip);
            return false;
        }

        $base = self::baseDir();
        if(!files::ensureFolder($base)){
            mklog(3, "Failed to ensure base install directory");
            @unlink($zip);
            return false;
        }

        // The zip holds one top folder (e.g. jdk-21.0.5+11-jre), so it lands as ...\Java\jdk-21.0.5+11-jre\bin\java.exe.
        echo "Extracting Java $major...\n";
        $archive = new ZipArchive();
        $ok = $archive->open($zip) === true && $archive->extractTo($base);
        if($ok){
            $archive->close();
        }
        @unlink($zip);

        if(!$ok){
            mklog(3, "Failed to extract the Java $major download");
            return false;
        }
        return true;
    }

    private static function baseDir():string{
        return getenv('LOCALAPPDATA') . '\\Programs\\Java';
    }

    //Linux
    private static function installLinux(int $major, bool $jdk):bool{
        $manager = linuxcmd::packageManager();
        if($manager === null){
            mklog(3, "Automatic Java install needs apt (Ubuntu/Debian) or dnf (Fedora), please install Java $major with your package manager");
            return false;
        }
        if(!is_admin::check()){
            mklog(1, "Installing Java needs root, you may be asked for your sudo password");
        }

        if($manager === 'apt'){
            // Headless: no desktop libraries, which servers don't need.
            $package = "openjdk-$major-" . ($jdk ? 'jdk' : 'jre') . '-headless';
            echo "Installing Java $major with apt, this can take a few minutes...\n";
            if(!linuxcmd::install(['apt' => $package])){
                mklog(3, "Failed to install $package with apt, this release may not have Java $major");
                return false;
            }
            return true;
        }

        // Fedora's own OpenJDK first, it only has the newest LTS (25 on Fedora 43 to 45). -devel is its JDK, -headless its runtime.
        echo "Installing Java $major with dnf, this can take a few minutes...\n";
        $fedora = "java-$major-openjdk-" . ($jdk ? 'devel' : 'headless');
        if(self::dnfHasPackage($fedora)){
            if(linuxcmd::install(['dnf' => $fedora])){
                return true;
            }
            mklog(2, "Failed to install $fedora, trying Eclipse Temurin");
        }

        // Older (and newer) versions are Eclipse Temurin's packages, Fedora's own way to install them.
        $temurin = "temurin-$major-" . ($jdk ? 'jdk' : 'jre');
        if(!self::enableTemurinRepository()){
            mklog(3, "Java $major is not in this system's repositories, and Adoptium's Eclipse Temurin repository couldn't be set up");
            return false;
        }
        // Tried rather than looked up first: the repository was maybe only just turned on, and its list may need root to download.
        if(!linuxcmd::install(['dnf' => $temurin])){
            mklog(3, "Failed to install $fedora or $temurin with dnf, Java $major may not be built for this system");
            return false;
        }
        return true;
    }

    /**
     * Whether dnf can install a package (from any enabled repository), without installing it.
     */
    private static function dnfHasPackage(string $package):bool{
        // As this user: dnf keeps a metadata cache per user, so this doesn't need root.
        exec('dnf -q list --available ' . cmd::arg($package) . ' >/dev/null 2>&1', $_, $code);
        if($code === 0){
            return true;
        }
        // Installed already counts too (e.g. installed by hand without its java in /usr/lib/jvm yet).
        return linuxcmd::isInstalled(['dnf' => $package]);
    }

    /**
     * Turns on Adoptium's Eclipse Temurin repository, from Fedora's adoptium-temurin-java-repository package (installed by default on
     * Fedora 42+, but off). Only that repository: not "fedora-third-party enable", which also turns on Chrome, Steam, Nvidia's...
     */
    private static function enableTemurinRepository():bool{
        $file = '/etc/yum.repos.d/adoptium-temurin-java-repository.repo';
        if(!is_file($file)){
            if(!linuxcmd::install(['dnf' => 'adoptium-temurin-java-repository']) || !is_file($file)){
                mklog(3, "Failed to install adoptium-temurin-java-repository, the package that sets up Eclipse Temurin's repository");
                return false;
            }
        }

        // The repository ids are the [sections] of its file.
        $content = (string) @file_get_contents($file);
        preg_match_all('/^\s*\[([^\]\s]+)\]\s*$/m', $content, $matches);
        $ids = array_unique($matches[1]);
        if($ids === []){
            mklog(3, "No repository found in $file");
            return false;
        }

        foreach($ids as $id){
            if(self::repositoryEnabled($content, $id)){
                continue;
            }
            mklog(1, "Turning on the $id repository (Eclipse Temurin)");
            // dnf5 (Fedora 41+) and dnf4 spell this differently.
            if(linuxcmd::sudo('dnf config-manager setopt ' . cmd::arg($id . '.enabled=1')) !== 0
                && linuxcmd::sudo('dnf config-manager --set-enabled ' . cmd::arg($id)) !== 0){
                mklog(3, "Failed to turn on the $id repository");
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a repository is on, from its .repo file: enabled=1 in its section (or no enabled line, which means on).
     */
    private static function repositoryEnabled(string $content, string $id):bool{
        if(preg_match('/^\s*\[' . preg_quote($id, '/') . '\]\s*$(.*?)(?=^\s*\[|\z)/ms', $content, $m) !== 1){
            return false;
        }
        if(preg_match('/^\s*enabled\s*=\s*(\S+)/mi', $m[1], $e) !== 1){
            return true;
        }
        return in_array(strtolower($e[1]), ['1', 'true', 'yes'], true);
    }

    //Both
    /**
     * Turns a version match into a major version, "1.8" style versions are Java 8.
     */
    private static function major(array $match):int{
        $first = (int) $match[1];
        return ($first === 1 && isset($match[2])) ? (int) $match[2] : $first;
    }
}
